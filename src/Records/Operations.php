<?php

namespace Tarandaly\DataApi\Records;

use Tarandaly\DataApi\Context;

/**
 * The writes of the API, shared by the record routes and the batch route, so that an operation of
 * a batch is authorized and validated exactly like the single request it stands for.
 */
final class Operations
{
    public function __construct(
        private readonly RecordService $records,
        private readonly IdempotencyGuard $idempotency,
    ) {}

    /**
     * @param  array<array-key, mixed>  $data
     */
    public function create(Context $context, string $table, array $data, ?string $idempotencyKey = null): Outcome
    {
        $resource = $this->records->resource($table, $context, 'create');
        $create = function () use ($resource, $table, $data, $context): Outcome {
            $record = $this->records->create($resource, $data, $context);

            return Outcome::saved(201, $record, self::location($table, $record[$resource->keyName()] ?? null));
        };
        if ($idempotencyKey === null) {
            return $create();
        }

        return $this->idempotency->once(
            $context,
            $idempotencyKey,
            IdempotencyGuard::fingerprint($table, $data),
            $resource->newModel()->getConnectionName(),
            $create,
        );
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>|null  $ifMatch
     */
    public function update(Context $context, string $table, string $id, array $data, ?array $ifMatch): Outcome
    {
        $resource = $this->records->resource($table, $context, 'update');

        return Outcome::saved(200, $this->records->update($resource, $id, $data, $ifMatch, $context));
    }

    /**
     * @param  list<string>|null  $ifMatch
     */
    public function delete(Context $context, string $table, string $id, ?array $ifMatch): Outcome
    {
        $resource = $this->records->resource($table, $context, 'delete');
        $this->records->delete($resource, $id, $ifMatch, $context);

        return Outcome::deleted();
    }

    private static function location(string $table, mixed $key): ?string
    {
        if (! is_int($key) && ! is_string($key)) {
            return null;
        }

        return route('tarandaly-data-api.records.show', ['table' => $table, 'id' => $key]);
    }
}
