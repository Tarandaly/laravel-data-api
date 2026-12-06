<?php

namespace Tarandaly\DataApi\Changes;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tarandaly\DataApi\Resource;

/**
 * Writes the change feed. A change is written once the transaction that made it commits, so the
 * feed never announces a change that was rolled back, and a change becomes visible right after
 * its position is taken (see `ChangeFeed` for how late commits are handled).
 */
class ChangeRecorder
{
    private int $paused = 0;

    /**
     * Records that a record of `$resource` was created or changed (`upsert`) or deleted (`delete`).
     */
    public function record(Resource $resource, string $key, string $op, ?string $tenant): void
    {
        if (! in_array($op, [Change::UPSERT, Change::DELETE], true)) {
            throw new InvalidArgumentException("Unknown change [{$op}]: use upsert or delete.");
        }
        if ($this->paused > 0) {
            return;
        }
        $row = [
            'table_name' => $resource::table(),
            'record_key' => mb_substr($key, 0, 255),
            'op' => $op,
            'tenant' => $tenant !== null ? mb_substr($tenant, 0, 191) : null,
        ];
        DB::afterCommit(fn () => $this->insert($row));
    }

    /**
     * Records what an Eloquent event of a published model means for the feed.
     */
    public function modelEvent(Resource $resource, Model $model, string $event): void
    {
        $key = (string) $model->getKey();
        if ($key === '') {
            return;
        }
        $tenant = $resource->tenant($model);
        switch ($event) {
            case 'created':
            case 'restored':
                $this->record($resource, $key, Change::UPSERT, $tenant);
                break;
            case 'updated':
                $before = $this->original($model);
                $oldKey = (string) $before->getKey();
                $oldTenant = $resource->tenant($before);
                if ($oldKey !== '' && $oldKey !== $key) {
                    // The key changed: clients drop the record under its old key.
                    $this->record($resource, $oldKey, Change::DELETE, $oldTenant);
                } elseif ($oldTenant !== $tenant) {
                    // The record moved to another tenant: the tokens of the old one are told it
                    // left (the feed sends it to them as a deletion, as they can no longer see it).
                    $this->record($resource, $key, Change::UPSERT, $oldTenant);
                }
                $this->record($resource, $key, Change::UPSERT, $tenant);
                break;
            case 'deleted':
            case 'forceDeleted':
                $this->record($resource, $key, Change::DELETE, $tenant);
                break;
        }
    }

    /**
     * Runs `$callback` without recording changes, for example a large import that clients will
     * download again anyway. Record what you need afterwards with `DataApi::recordChange()`.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withoutRecording(callable $callback): mixed
    {
        $this->paused++;
        try {
            return $callback();
        } finally {
            $this->paused--;
        }
    }

    /** The current time as stored in the feed: UTC with microseconds. */
    public static function now(): string
    {
        return Carbon::now('UTC')->format('Y-m-d H:i:s.u');
    }

    /**
     * @param  array{table_name: string, record_key: string, op: string, tenant: string|null}  $row
     */
    private function insert(array $row): void
    {
        Change::query()->insert($row + ['created_at' => self::now()]);
    }

    /** The model with the attributes it had before the update being recorded. */
    private function original(Model $model): Model
    {
        $before = $model->newInstance([], true);
        $before->setRawAttributes($model->getRawOriginal(), true);

        return $before;
    }
}
