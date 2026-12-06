<?php

namespace Tarandaly\DataApi\Records;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tarandaly\DataApi\Context;
use Tarandaly\DataApi\DataApi;
use Tarandaly\DataApi\Http\ProblemException;
use Tarandaly\DataApi\Resource;
use Throwable;

/**
 * Creates, reads, changes and deletes records for a context. Every operation checks, in order:
 * the resource allows the action, the token has the ability, the resource (policy) authorizes it,
 * the record is within the resource's scope, the version matches, and the values are valid.
 */
final class RecordService
{
    public function __construct(
        private readonly DataApi $api,
        private readonly Serializer $serializer,
        private readonly RecordValidator $validator,
    ) {}

    public function resource(string $table, Context $context, string $action): Resource
    {
        $resource = $this->api->resource($table);
        if ($resource === null || ! $this->api->abilities($resource, $context)['read']) {
            throw ProblemException::notFound();
        }
        if ($action !== 'read' && (! in_array($action, $resource::actions(), true) || ! $context->can($table, $action))) {
            throw ProblemException::forbidden("The token may not {$action} records of [{$table}].");
        }

        return $resource;
    }

    /** A record within the resource's scope that the context may read. */
    public function find(Resource $resource, string $id, Context $context, bool $lock = false): Model
    {
        $this->checkKey($resource, $id);
        $query = $resource->query($context)->whereKey($id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $model = $query->first();
        if ($model === null || ! $resource->authorize('read', $model, $context)) {
            throw ProblemException::notFound();
        }

        return $model;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed> the saved record
     */
    public function create(Resource $resource, array $data, Context $context): array
    {
        if (! $resource->authorize('create', null, $context)) {
            throw ProblemException::forbidden();
        }
        $values = $this->validator->validate($resource, $data, $context, null);
        $model = $resource->newModel();

        return $this->transaction($model, function () use ($resource, $model, $values, $context) {
            foreach ($resource->publishedFields() as $field) {
                if ($field->isReadOnly()) {
                    continue;
                }
                if (array_key_exists($field->name, $values)) {
                    $model->setAttribute($field->getAttribute(), Values::toAttribute($field, $values[$field->name], $model));
                } elseif ($field->hasDefault()) {
                    $model->setAttribute($field->getAttribute(), Values::toAttribute($field, $field->getDefault(), $model));
                }
            }
            $resource->creating($model, $values, $context);
            $this->save($model);
            $model->refresh();

            return $this->serializer->record($resource, $model);
        });
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  list<string>|null  $ifMatch
     * @return array<string, mixed> the saved record
     */
    public function update(Resource $resource, string $id, array $data, ?array $ifMatch, Context $context): array
    {
        $this->requireIfMatch($ifMatch);
        $model = $resource->newModel();

        return $this->transaction($model, function () use ($resource, $id, $data, $ifMatch, $context) {
            $model = $this->find($resource, $id, $context, lock: true);
            if (! $resource->authorize('update', $model, $context)) {
                throw ProblemException::forbidden();
            }
            $this->checkVersion($resource, $model, $ifMatch);
            $values = $this->validator->validate($resource, $data, $context, $model);
            foreach ($resource->publishedFields() as $field) {
                if (! $field->isReadOnly() && array_key_exists($field->name, $values)) {
                    $model->setAttribute($field->getAttribute(), Values::toAttribute($field, $values[$field->name], $model));
                }
            }
            $resource->updating($model, $values, $context);
            $this->save($model);
            $model->refresh();

            return $this->serializer->record($resource, $model);
        });
    }

    /**
     * @param  list<string>|null  $ifMatch
     */
    public function delete(Resource $resource, string $id, ?array $ifMatch, Context $context): void
    {
        $this->requireIfMatch($ifMatch);
        $this->transaction($resource->newModel(), function () use ($resource, $id, $ifMatch, $context) {
            $model = $this->find($resource, $id, $context, lock: true);
            if (! $resource->authorize('delete', $model, $context)) {
                throw ProblemException::forbidden();
            }
            $this->checkVersion($resource, $model, $ifMatch);
            $resource->deleting($model, $context);
            try {
                $model->delete();
            } catch (Throwable $e) {
                if ($e instanceof QueryException && $this->isConstraintViolation($e)) {
                    throw ProblemException::conflict('This record cannot be deleted because other records use it.');
                }
                throw $e;
            }

            return null;
        });
    }

    /**
     * @param  list<string>|null  $ifMatch
     */
    private function checkVersion(Resource $resource, Model $model, ?array $ifMatch): void
    {
        if ($ifMatch === null) {
            return;
        }
        $current = $this->serializer->version($resource, $model);
        if (! IfMatch::matches($ifMatch, $current)) {
            throw ProblemException::make(
                412,
                'version_mismatch',
                'The record changed since version '.($ifMatch[0] ?? '').'.',
                ['current' => $this->serializer->record($resource, $model)],
                ['ETag' => IfMatch::quote($current)],
            );
        }
    }

    /**
     * @param  list<string>|null  $ifMatch
     */
    private function requireIfMatch(?array $ifMatch): void
    {
        if ($ifMatch === null && config('tarandaly-data-api.require_if_match', false)) {
            throw ProblemException::make(428, 'precondition_required', 'Send If-Match with the version of the record you saw.');
        }
    }

    private function checkKey(Resource $resource, string $id): void
    {
        $valid = match ($resource->keyType()) {
            'integer' => preg_match('/^-?\d{1,19}$/', $id) === 1,
            'uuid' => preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $id) === 1,
            default => preg_match('/^[A-Za-z0-9._~:@-]{1,255}$/', $id) === 1,
        };
        if (! $valid) {
            throw ProblemException::notFound();
        }
    }

    private function save(Model $model): void
    {
        try {
            $model->save();
        } catch (QueryException $e) {
            if ($this->isConstraintViolation($e)) {
                throw ProblemException::validation(['_' => ['The values break a rule of the database (a duplicate or a missing related record).']]);
            }
            throw $e;
        }
    }

    private function isConstraintViolation(QueryException $e): bool
    {
        $state = (string) ($e->errorInfo[0] ?? $e->getCode());

        return str_starts_with($state, '23') || str_contains(strtolower($e->getMessage()), 'constraint');
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function transaction(Model $model, Closure $callback): mixed
    {
        return DB::connection($model->getConnectionName())->transaction($callback);
    }
}
