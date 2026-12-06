<?php

namespace Tarandaly\DataApi\Changes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Tarandaly\DataApi\Context;
use Tarandaly\DataApi\DataApi;
use Tarandaly\DataApi\Http\ProblemException;
use Tarandaly\DataApi\Records\Serializer;
use Tarandaly\DataApi\Resource;

/**
 * Reads the change feed for a context (section 11 of the specification).
 *
 * Positions are the ids of the feed's rows. A row id is taken when the row is written, which is
 * right after the change commits; a smaller id can still appear for a moment after a larger one
 * (two requests writing at once). So the feed never hands out a position past a gap in the ids
 * that is younger than `changes.gap_seconds`: the position it gives is the "horizon", below which
 * every id is either visible or will never appear.
 */
class ChangeFeed
{
    public function __construct(
        private readonly DataApi $api,
        private readonly Serializer $serializer,
    ) {}

    /** Reads a cursor sent by a client: null when absent. */
    public static function parseCursor(mixed $cursor): ?int
    {
        if ($cursor === null || $cursor === '') {
            return null;
        }
        if (! is_string($cursor) || preg_match('/^(0|[1-9]\d{0,18})$/', $cursor) !== 1) {
            throw ProblemException::invalid('invalid_cursor', 'The cursor is not valid; start again without it.');
        }

        return (int) $cursor;
    }

    /**
     * The position every change up to which can be served safely.
     */
    public function horizon(): int
    {
        $gap = max(0, (int) config('tarandaly-data-api.changes.gap_seconds', 5));
        if ($gap === 0) {
            // No wait for late commits: right only where changes are written one at a time.
            return (int) (Change::query()->max('id') ?? 0);
        }
        $cut = Carbon::now('UTC')->subSeconds($gap)->format('Y-m-d H:i:s.u');

        // The newest change old enough that nothing below it can still appear.
        $settled = (int) (Change::query()->where('created_at', '<', $cut)->orderByDesc('id')->value('id') ?? 0);

        // Younger changes count while their ids follow each other without a gap. Before any change
        // is old enough, ids are expected to start at 1: a first change with a larger id waits until
        // it is old enough, since a smaller id could still appear (MySQL and PostgreSQL do not reuse
        // the ids of rolled-back inserts, so a new feed may also start further on).
        $horizon = $settled;
        $young = Change::query()->where('id', '>', $settled)->orderBy('id')->limit(10000)->pluck('id');
        foreach ($young as $id) {
            $id = (int) $id;
            if ($id !== $horizon + 1) {
                break;
            }
            $horizon = $id;
        }

        return $horizon;
    }

    /**
     * The changes after `$since`, oldest first, as the context sees them.
     *
     * @param  list<string>  $tables  the tables to include (already checked as readable)
     * @return array{changes: list<array<string, mixed>>, next_cursor: string, has_more: bool}
     */
    public function read(Context $context, int $since, array $tables, int $limit, bool $includeRecords): array
    {
        $this->checkCursor($since);
        $horizon = max($since, $this->horizon());

        $query = Change::query()
            ->where('id', '>', $since)
            ->where('id', '<=', $horizon)
            ->whereIn('op', [Change::UPSERT, Change::DELETE])
            ->whereIn('table_name', $tables)
            ->orderBy('id')
            ->limit($limit + 1);
        if ($context->tenant() !== null) {
            $tenant = $context->tenant();
            $query->where(fn (Builder $q) => $q->whereNull('tenant')->orWhere('tenant', $tenant));
        }
        /** @var list<Change> $rows */
        $rows = $query->get()->all();

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            $rows = array_slice($rows, 0, $limit);
        }
        $next = $hasMore ? (int) $rows[count($rows) - 1]->id : $horizon;

        return [
            'changes' => $this->present($context, $this->collapse($rows), $includeRecords),
            'next_cursor' => (string) $next,
            'has_more' => $hasMore,
        ];
    }

    /**
     * Removes changes older than `$days` days. The newest removed position is kept as a `pruned`
     * marker, so that a cursor older than what is kept is recognized (410 cursor_expired).
     *
     * @return int the number of changes removed
     */
    public function prune(int $days): int
    {
        $cut = Carbon::now('UTC')->subDays(max(1, $days))->format('Y-m-d H:i:s.u');
        $floor = Change::query()->where('created_at', '<', $cut)->orderByDesc('id')->value('id');
        if ($floor === null) {
            return 0;
        }
        $removed = 0;
        do {
            $ids = Change::query()->where('id', '<', $floor)->orderBy('id')->limit(5000)->pluck('id')->all();
            if ($ids !== []) {
                $removed += Change::query()->whereIn('id', $ids)->delete();
            }
        } while (count($ids) === 5000);

        $marker = Change::query()->whereKey($floor)->first();
        if ($marker !== null && $marker->op !== Change::PRUNED) {
            $marker->forceFill(['op' => Change::PRUNED, 'tenant' => null])->save();
            $removed++;
        }

        return $removed;
    }

    /**
     * A cursor older than what the feed keeps, or newer than anything it ever had (the database was
     * restored or reset), cannot be followed: the client must download the tables again.
     */
    private function checkCursor(int $since): void
    {
        /** @var Change|null $oldest */
        $oldest = Change::query()->orderBy('id')->first(['id', 'op']);
        $newest = (int) (Change::query()->max('id') ?? 0);
        $expired = ($oldest !== null && $oldest->op === Change::PRUNED && $since < (int) $oldest->id)
            || $since > $newest;
        if ($expired) {
            throw ProblemException::make(410, 'cursor_expired', 'The change feed no longer goes back that far. Download the tables again.');
        }
    }

    /**
     * Keeps only the latest change of each record, in the order of those latest changes.
     *
     * @param  list<Change>  $rows
     * @return list<Change>
     */
    private function collapse(array $rows): array
    {
        $latest = [];
        foreach ($rows as $row) {
            $id = $row->table_name."\0".$row->record_key;
            unset($latest[$id]);
            $latest[$id] = $row;
        }

        return array_values($latest);
    }

    /**
     * Turns rows into changes as the context sees the records now: a record it cannot see (any
     * more) is a deletion.
     *
     * @param  list<Change>  $rows
     * @return list<array<string, mixed>>
     */
    private function present(Context $context, array $rows, bool $includeRecords): array
    {
        $models = $this->load($context, $rows);
        $changes = [];
        foreach ($rows as $row) {
            $resource = $this->api->resource($row->table_name);
            if ($resource === null) {
                continue;
            }
            $model = $row->op === Change::UPSERT ? ($models[$row->table_name][$row->record_key] ?? null) : null;
            $record = $model !== null ? $this->serializer->record($resource, $model) : null;
            $change = [
                'table' => $row->table_name,
                'op' => $record !== null ? Change::UPSERT : Change::DELETE,
                'id' => $resource->keyType() === 'integer' && preg_match('/^-?\d+$/', $row->record_key) === 1 ? (int) $row->record_key : $row->record_key,
            ];
            if ($record !== null) {
                $change['version'] = $record['_version'];
            }
            $change['at'] = Carbon::parse($row->created_at, 'UTC')->format('Y-m-d\TH:i:s.v\Z');
            if ($record !== null && $includeRecords) {
                $change['data'] = $record;
            }
            $changes[] = $change;
        }

        return $changes;
    }

    /**
     * Loads the records of the upserts with the context's scope, one query per table.
     *
     * @param  list<Change>  $rows
     * @return array<string, array<string, Model>>
     */
    private function load(Context $context, array $rows): array
    {
        $keys = [];
        foreach ($rows as $row) {
            if ($row->op === Change::UPSERT) {
                $keys[$row->table_name][] = $row->record_key;
            }
        }
        $models = [];
        foreach ($keys as $table => $list) {
            $resource = $this->api->resource($table);
            if (! $resource instanceof Resource) {
                continue;
            }
            foreach (array_chunk(array_values(array_unique($list)), 500) as $chunk) {
                foreach ($resource->query($context)->whereKey($chunk)->get() as $model) {
                    if ($resource->authorize('read', $model, $context)) {
                        $models[$table][(string) $model->getKey()] = $model;
                    }
                }
            }
        }

        return $models;
    }
}
