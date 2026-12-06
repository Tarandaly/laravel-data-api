<?php

namespace Tarandaly\DataApi\Records;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tarandaly\DataApi\DataApi;
use Tarandaly\DataApi\Field;
use Tarandaly\DataApi\FieldKind;
use Tarandaly\DataApi\Http\ProblemException;
use Tarandaly\DataApi\Resource;
use Throwable;

/**
 * A list request: filters, search, sorting and paging, applied only to declared fields and only
 * as bound values.
 *
 * Without `sort`, pages follow the key (keyset paging: fast and stable while records change,
 * which is what clients downloading a table need). With `sort`, the cursor holds an offset tied
 * to the query it was made for.
 */
final class ListQuery
{
    /** @var list<array{field: Field, op: string, value: string}> */
    private array $filters = [];

    private ?string $search = null;

    /** @var list<array{field: Field, desc: bool}> */
    private array $sort = [];

    private int $limit;

    /** @var array<string, mixed>|null */
    private ?array $cursor = null;

    /** @var list<string>|null */
    private ?array $only = null;

    private bool $count = false;

    private readonly DataApi $api;

    /**
     * @param  array<string, mixed>  $query  the query string
     */
    public function __construct(private readonly Resource $resource, array $query, ?DataApi $api = null)
    {
        $this->api = $api ?? app(DataApi::class);
        $this->parseFilters($query['filter'] ?? null);
        $this->parseSearch($query['search'] ?? null);
        $this->parseSort($query['sort'] ?? null);
        $this->parseLimit($query['limit'] ?? null);
        $this->parseFields(array_key_exists('fields', $query) ? $query['fields'] : false);
        $this->count = filter_var($query['count'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $this->parseCursor($query['cursor'] ?? null);
    }

    /** @return list<string>|null */
    public function only(): ?array
    {
        return $this->only;
    }

    /**
     * Runs the query on the resource's scoped builder.
     *
     * @param  Builder<Model>  $query
     * @return array{models: Collection<int, Model>, next_cursor: string|null, has_more: bool, total: int|null}
     */
    public function run(Builder $query): array
    {
        foreach ($this->filters as $filter) {
            $this->applyFilter($query, $filter['field'], $filter['op'], $filter['value']);
        }
        if ($this->search !== null) {
            $this->applySearch($query, $this->search);
        }
        $total = $this->count ? (clone $query)->count() : null;
        $key = $query->getModel()->getQualifiedKeyName();

        if ($this->sort === []) {
            $query->orderBy($key);
            if ($this->cursor !== null) {
                $query->where($key, '>', $this->cursor['k']);
            }
        } else {
            foreach ($this->sort as $sort) {
                $query->orderBy($query->qualifyColumn($sort['field']->getAttribute()), $sort['desc'] ? 'desc' : 'asc');
            }
            $query->orderBy($key);
            $query->offset((int) ($this->cursor['o'] ?? 0));
        }

        $models = $query->limit($this->limit + 1)->get();
        $hasMore = $models->count() > $this->limit;
        $models = $models->take($this->limit)->values();
        $next = null;
        if ($hasMore) {
            $last = $models->last();
            $next = $this->sort === []
                ? $this->encode(['k' => $last?->getKey()])
                : $this->encode(['o' => (int) ($this->cursor['o'] ?? 0) + $this->limit, 'q' => $this->signature()]);
        }

        return ['models' => $models, 'next_cursor' => $next, 'has_more' => $hasMore, 'total' => $total];
    }

    // --- Parsing ---------------------------------------------------------

    private function parseFilters(mixed $filters): void
    {
        if ($filters === null) {
            return;
        }
        if (! is_array($filters)) {
            throw ProblemException::invalid('invalid_filter', 'Write filters as filter[field][operator]=value.');
        }
        foreach ($filters as $name => $spec) {
            $field = is_string($name) ? $this->resource->field($name) : null;
            if ($field === null || $field->getFilterable() === []) {
                throw ProblemException::invalid('invalid_filter', 'The field ['.$name.'] cannot be filtered.');
            }
            $pairs = is_array($spec) ? $spec : ['eq' => $spec];
            foreach ($pairs as $op => $value) {
                if (! is_string($op) || ! in_array($op, $field->getFilterable(), true)) {
                    throw ProblemException::invalid('invalid_filter', 'The field ['.$name.'] cannot be filtered with ['.$op.'].');
                }
                if (! is_scalar($value) && $value !== null) {
                    throw ProblemException::invalid('invalid_filter', 'The value of the filter on ['.$name.'] must be text.');
                }
                $this->filters[] = ['field' => $field, 'op' => $op, 'value' => (string) $value];
            }
        }
    }

    private function parseSearch(mixed $search): void
    {
        if ($search === null || $search === '') {
            return;
        }
        if (! is_string($search) || mb_strlen($search) > 200) {
            throw ProblemException::invalid('invalid_request', 'The search is limited to 200 characters.');
        }
        $searchable = array_filter($this->resource->publishedFields(), fn (Field $f) => $f->isSearchable());
        if ($searchable === []) {
            throw ProblemException::invalid('invalid_request', 'This table cannot be searched.');
        }
        $this->search = trim($search);
    }

    private function parseSort(mixed $sort): void
    {
        if ($sort === null || $sort === '') {
            return;
        }
        if (! is_string($sort) || strlen($sort) > 512) {
            throw ProblemException::invalid('invalid_sort', 'Write the sort as a comma-separated list of fields.');
        }
        foreach (explode(',', $sort) as $part) {
            $desc = str_starts_with($part, '-');
            $name = ltrim($part, '-');
            if ($name === $this->resource->keyName()) {
                continue;
            }
            $field = $this->resource->field($name);
            if ($field === null || ! $field->isSortable()) {
                throw ProblemException::invalid('invalid_sort', 'The field ['.$name.'] cannot be sorted.');
            }
            $this->sort[] = ['field' => $field, 'desc' => $desc];
        }
    }

    private function parseLimit(mixed $limit): void
    {
        $default = (int) config('tarandaly-data-api.pagination.default', 100);
        $max = (int) config('tarandaly-data-api.pagination.max', 500);
        if ($limit === null || $limit === '') {
            $this->limit = min($default, $max);

            return;
        }
        if (! is_string($limit) && ! is_int($limit) || filter_var($limit, FILTER_VALIDATE_INT) === false || (int) $limit < 1) {
            throw ProblemException::invalid('invalid_request', 'The limit must be a positive whole number.');
        }
        $this->limit = min((int) $limit, $max);
    }

    private function parseFields(mixed $fields): void
    {
        if ($fields === false) {
            return;
        }
        if (! is_string($fields) && $fields !== null) {
            throw ProblemException::invalid('invalid_request', 'Write the fields as a comma-separated list.');
        }
        $this->only = [];
        foreach (array_filter(explode(',', (string) $fields), fn ($n) => $n !== '') as $name) {
            if ($this->resource->field($name) === null) {
                throw ProblemException::invalid('invalid_request', 'The field ['.$name.'] does not exist.');
            }
            $this->only[] = $name;
        }
    }

    private function parseCursor(mixed $cursor): void
    {
        if ($cursor === null || $cursor === '') {
            return;
        }
        $decoded = is_string($cursor) && strlen($cursor) <= 1024 ? $this->decode($cursor) : null;
        $valid = $decoded !== null && ($this->sort === []
            ? array_key_exists('k', $decoded) && (is_int($decoded['k']) || is_string($decoded['k']))
            : isset($decoded['o'], $decoded['q']) && is_int($decoded['o']) && $decoded['o'] >= 0 && $decoded['q'] === $this->signature());
        if (! $valid) {
            throw ProblemException::invalid('invalid_cursor', 'The cursor is not valid for this list; start again without it.');
        }
        $this->cursor = $decoded;
    }

    // --- Applying --------------------------------------------------------

    /**
     * @param  Builder<Model>  $query
     */
    private function applyFilter(Builder $query, Field $field, string $op, string $raw): void
    {
        $column = $query->qualifyColumn($field->getAttribute());
        $value = fn (string $v) => $this->cast($field, $v);
        $list = fn () => array_map($value, array_values(array_filter(array_map('trim', explode(',', $raw)), fn ($v) => $v !== '')));

        if ($field->kind === FieldKind::Date && ! in_array($op, ['empty', 'not_empty'], true)) {
            $this->applyDateFilter($query, $field, $column, $op, $op === 'eq' || $op === 'neq' || $op === 'lt' || $op === 'lte' || $op === 'gt' || $op === 'gte' ? [$value($raw)] : $list());

            return;
        }

        match ($op) {
            'eq' => $query->where($column, '=', $value($raw)),
            'neq' => $query->where(fn (Builder $q) => $q->where($column, '!=', $value($raw))->orWhereNull($column)),
            'lt' => $query->where($column, '<', $value($raw)),
            'lte' => $query->where($column, '<=', $value($raw)),
            'gt' => $query->where($column, '>', $value($raw)),
            'gte' => $query->where($column, '>=', $value($raw)),
            'in' => $query->whereIn($column, $list()),
            'not_in' => $query->where(fn (Builder $q) => $q->whereNotIn($column, $list())->orWhereNull($column)),
            'between' => $this->between($query, $field, $column, $list()),
            'contains' => $field->kind === FieldKind::MultiSelect
                ? $this->like($query, $column, '%"'.$this->escape($raw).'"%', 'and', true)
                : $this->like($query, $column, '%'.$this->escape($raw).'%'),
            'starts_with' => $this->like($query, $column, $this->escape($raw).'%'),
            'ends_with' => $this->like($query, $column, '%'.$this->escape($raw)),
            'empty' => $this->empty($query, $field, $column, true),
            'not_empty' => $this->empty($query, $field, $column, false),
            default => throw ProblemException::invalid('invalid_filter', 'Unknown operator ['.$op.'].'),
        };
    }

    /**
     * Days compare as ranges (`>= day` and `< next day`), so that a date stored with a time of
     * day (as Eloquent's date cast does) still matches its day, and indexes are still used.
     *
     * @param  Builder<Model>  $query
     * @param  list<mixed>  $days  checked `YYYY-MM-DD` values
     */
    private function applyDateFilter(Builder $query, Field $field, string $column, string $op, array $days): void
    {
        $next = fn (string $day): string => Carbon::createFromFormat('!Y-m-d', $day, 'UTC')?->addDay()->format('Y-m-d') ?? $day;
        $on = fn (Builder $q, string $day) => $q->where($column, '>=', $day)->where($column, '<', $next($day));
        $anyOf = function (Builder $q) use ($days, $on): void {
            foreach ($days as $day) {
                $q->orWhere(fn (Builder $w) => $on($w, (string) $day));
            }
        };
        $first = (string) ($days[0] ?? '');

        match ($op) {
            'eq' => $query->where(fn (Builder $q) => $on($q, $first)),
            'neq' => $query->where(fn (Builder $q) => $q->where($column, '<', $first)->orWhere($column, '>=', $next($first))->orWhereNull($column)),
            'lt' => $query->where($column, '<', $first),
            'lte' => $query->where($column, '<', $next($first)),
            'gt' => $query->where($column, '>=', $next($first)),
            'gte' => $query->where($column, '>=', $first),
            'in' => $query->where($anyOf),
            'not_in' => $query->where(fn (Builder $q) => $q->whereNot($anyOf)->orWhereNull($column)),
            'between' => count($days) === 2
                ? $query->where($column, '>=', (string) $days[0])->where($column, '<', $next((string) $days[1]))
                : throw ProblemException::invalid('invalid_filter', 'The filter between on ['.$field->name.'] needs two values.'),
            default => throw ProblemException::invalid('invalid_filter', 'Unknown operator ['.$op.'].'),
        };
    }

    /**
     * @param  Builder<Model>  $query
     * @param  list<mixed>  $values
     */
    private function between(Builder $query, Field $field, string $column, array $values): void
    {
        if (count($values) !== 2) {
            throw ProblemException::invalid('invalid_filter', 'The filter between on ['.$field->name.'] needs two values.');
        }
        $query->whereBetween($column, $values);
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function empty(Builder $query, Field $field, string $column, bool $empty): void
    {
        $textual = $field->kind->isTextual() || in_array($field->kind, [FieldKind::Select, FieldKind::Color], true);
        $list = in_array($field->kind, [FieldKind::MultiSelect, FieldKind::Json], true);
        $text = new TextColumn($column, $query->getModel()->getConnection()->getDriverName());
        $blank = ['', '[]', '{}', 'null'];
        if ($empty) {
            $query->where(function (Builder $q) use ($column, $textual, $list, $text, $blank) {
                $q->whereNull($column);
                if ($textual) {
                    $q->orWhere($column, '=', '');
                }
                if ($list) {
                    $q->orWhereIn($text, $blank);
                }
            });
        } else {
            $query->whereNotNull($column);
            if ($textual) {
                $query->where($column, '!=', '');
            }
            if ($list) {
                $query->whereNotIn($text, $blank);
            }
        }
    }

    /**
     * @param  Builder<Model>  $query
     */
    private function applySearch(Builder $query, string $term): void
    {
        $pattern = '%'.$this->escape($term).'%';
        $query->where(function (Builder $q) use ($pattern) {
            foreach ($this->resource->publishedFields() as $field) {
                if ($field->isSearchable()) {
                    $this->like($q, $q->qualifyColumn($field->getAttribute()), $pattern, 'or');
                }
            }
        });
    }

    /**
     * Case-insensitive LIKE with an escape character that means the same on SQLite, MySQL,
     * MariaDB, PostgreSQL and SQL Server.
     *
     * @param  Builder<Model>  $query
     */
    private function like(Builder $query, string $column, string $pattern, string $boolean = 'and', bool $structured = false): void
    {
        $driver = $query->getModel()->getConnection()->getDriverName();
        $query->whereRaw(new LikeExpression($column, $driver, $structured), [$driver === 'pgsql' ? $pattern : mb_strtolower($pattern)], $boolean);
    }

    private function escape(string $text): string
    {
        return LikeExpression::escape($text);
    }

    /** A filter value of the field's kind, refused when it does not fit. */
    private function cast(Field $field, string $value): mixed
    {
        $invalid = fn () => ProblemException::invalid('invalid_filter', 'The value ['.mb_substr($value, 0, 50).'] does not fit the field ['.$field->name.'].');

        return match ($field->kind) {
            FieldKind::Integer => preg_match('/^-?\d{1,16}$/', $value) === 1 ? (int) $value : throw $invalid(),
            FieldKind::Decimal => is_numeric($value) ? $value : throw $invalid(),
            FieldKind::Boolean => match (strtolower($value)) {
                'true', '1' => true,
                'false', '0' => false,
                default => throw $invalid(),
            },
            FieldKind::Date => preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : throw $invalid(),
            FieldKind::DateTime => $this->moment($value) ?? throw $invalid(),
            FieldKind::Time => preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $value) === 1
                ? (strlen($value) === 5 ? $value.':00' : $value)
                : throw $invalid(),
            FieldKind::Relation => Keys::fitsAddress($this->relatedKeyType($field), $value) ? $value : throw $invalid(),
            default => mb_strlen($value) <= 1000 ? $value : throw $invalid(),
        };
    }

    /** The key type of the table a relation points to (`string` when it is not published). */
    private function relatedKeyType(Field $field): string
    {
        return $this->api->relatedResource($field)?->keyType() ?? 'string';
    }

    private function moment(string $value): ?string
    {
        try {
            return Carbon::parse($value, 'UTC')->setTimezone((string) config('app.timezone', 'UTC'))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    /** Ties an offset cursor to the query it was made for. */
    private function signature(): string
    {
        $parts = [
            array_map(fn ($s) => [$s['field']->name, $s['desc']], $this->sort),
            array_map(fn ($f) => [$f['field']->name, $f['op'], $f['value']], $this->filters),
            $this->search,
        ];

        return substr(hash('sha256', (string) json_encode($parts)), 0, 12);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function encode(array $data): string
    {
        return rtrim(strtr(base64_encode((string) json_encode(['v' => 1] + $data)), '+/', '-_'), '=');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(string $cursor): ?array
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $cursor) !== 1) {
            return null;
        }
        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        $data = $json !== false ? json_decode($json, true) : null;

        return is_array($data) && ($data['v'] ?? null) === 1 ? $data : null;
    }
}
