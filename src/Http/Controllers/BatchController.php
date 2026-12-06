<?php

namespace Tarandaly\DataApi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tarandaly\DataApi\Context;
use Tarandaly\DataApi\DataApi;
use Tarandaly\DataApi\Http\Json;
use Tarandaly\DataApi\Http\Problem;
use Tarandaly\DataApi\Http\ProblemException;
use Tarandaly\DataApi\Http\RequestBody;
use Tarandaly\DataApi\Records\IdempotencyGuard;
use Tarandaly\DataApi\Records\Operations;
use Tarandaly\DataApi\Records\Outcome;
use Throwable;

/**
 * `POST /v1/batch`: several operations in order, atomic or not (section 10).
 */
final class BatchController
{
    private const TABLE_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

    private const KEY_PATTERN = '/^[A-Za-z0-9._~:@-]{1,255}$/';

    private const VERSION_PATTERN = '/^[A-Za-z0-9._~:-]{1,128}$/';

    public function __construct(
        private readonly Operations $operations,
        private readonly DataApi $api,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $max = config('tarandaly-data-api.batch.max_operations');
        if (! is_numeric($max) || (int) $max < 1) {
            throw ProblemException::notFound();
        }
        $max = min((int) $max, 1000);
        $context = Context::of($request);
        $body = RequestBody::object($request);

        $atomic = $body['atomic'] ?? false;
        if (! is_bool($atomic)) {
            throw ProblemException::invalid('invalid_request', 'atomic must be true or false.');
        }
        $operations = $body['operations'] ?? null;
        if (! is_array($operations) || ! array_is_list($operations) || $operations === []) {
            throw ProblemException::invalid('invalid_request', 'operations must be a list with at least one operation.');
        }
        if (count($operations) > $max) {
            throw ProblemException::make(413, 'payload_too_large', "A batch has at most {$max} operations.");
        }
        $parsed = [];
        foreach ($operations as $index => $operation) {
            $parsed[] = $this->parse($operation, $index);
        }

        return Json::response($atomic ? $this->runAtomic($context, $parsed) : $this->runEach($context, $parsed));
    }

    /**
     * @param  list<array{op: string, table: string, id: string|null, version: string|null, ref: string|null, idempotency_key: string|null, data: array<array-key, mixed>}>  $operations
     * @return array{committed: bool, results: list<array<string, mixed>>}
     */
    private function runEach(Context $context, array $operations): array
    {
        $results = [];
        foreach ($operations as $operation) {
            try {
                $results[] = $this->run($context, $operation)->toResult($operation['ref']);
            } catch (Throwable $e) {
                $results[] = $this->failure($e, $operation['ref']);
            }
        }

        return ['committed' => true, 'results' => $results];
    }

    /**
     * @param  list<array{op: string, table: string, id: string|null, version: string|null, ref: string|null, idempotency_key: string|null, data: array<array-key, mixed>}>  $operations
     * @return array{committed: bool, results: list<array<string, mixed>>}
     */
    private function runAtomic(Context $context, array $operations): array
    {
        $connections = [];
        foreach ($operations as $operation) {
            $resource = $this->api->resource($operation['table']);
            if ($resource !== null) {
                $name = $resource->newModel()->getConnectionName() ?? (string) config('database.default');
                $connections[$name] = true;
            }
        }
        if (count($connections) > 1) {
            throw ProblemException::invalid('invalid_request', 'An atomic batch cannot mix tables stored in different databases.');
        }
        $connection = array_key_first($connections);

        try {
            $results = DB::connection($connection)->transaction(function () use ($context, $operations): array {
                $results = [];
                foreach ($operations as $index => $operation) {
                    try {
                        $results[] = $this->run($context, $operation)->toResult($operation['ref']);
                    } catch (Throwable $e) {
                        throw new BatchRolledBack($index, $this->failure($e, $operation['ref']));
                    }
                }

                return $results;
            });

            return ['committed' => true, 'results' => $results];
        } catch (BatchRolledBack $stop) {
            // Every operation was undone; the results say which one failed.
            $out = [];
            foreach ($operations as $index => $operation) {
                if ($index === $stop->index) {
                    $out[] = $stop->result;

                    continue;
                }
                $problem = Problem::make(424, 'failed_dependency', 'Not applied because operation '.($stop->index + 1).' failed.');
                $out[] = ($operation['ref'] !== null ? ['ref' => $operation['ref']] : [])
                    + ['status' => 424, 'problem' => $problem->toArray()];
            }

            return ['committed' => false, 'results' => $out];
        }
    }

    /**
     * @param  array{op: string, table: string, id: string|null, version: string|null, ref: string|null, idempotency_key: string|null, data: array<array-key, mixed>}  $operation
     */
    private function run(Context $context, array $operation): Outcome
    {
        $ifMatch = $operation['version'] !== null ? [$operation['version']] : null;

        return match ($operation['op']) {
            'create' => $this->operations->create($context, $operation['table'], $operation['data'], $operation['idempotency_key']),
            'update' => $this->operations->update($context, $operation['table'], (string) $operation['id'], $operation['data'], $ifMatch),
            default => $this->operations->delete($context, $operation['table'], (string) $operation['id'], $ifMatch),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function failure(Throwable $e, ?string $ref): array
    {
        $problem = Problem::fromThrowable($e);
        if ($problem->status >= 500) {
            report($e);
        }
        $result = $ref !== null ? ['ref' => $ref] : [];

        return $result + ['status' => $problem->status, 'problem' => $problem->toArray()];
    }

    /**
     * Checks the shape of an operation; a malformed one makes the whole batch invalid.
     *
     * @return array{op: string, table: string, id: string|null, version: string|null, ref: string|null, idempotency_key: string|null, data: array<array-key, mixed>}
     */
    private function parse(mixed $operation, int $index): array
    {
        $n = $index + 1;
        $invalid = fn (string $what) => ProblemException::invalid('invalid_request', "Operation {$n}: {$what}");
        if (! is_array($operation) || (array_is_list($operation) && $operation !== [])) {
            throw $invalid('must be an object.');
        }
        $op = $operation['op'] ?? null;
        if (! in_array($op, ['create', 'update', 'delete'], true)) {
            throw $invalid('op must be create, update or delete.');
        }
        $table = $operation['table'] ?? null;
        if (! is_string($table) || preg_match(self::TABLE_PATTERN, $table) !== 1) {
            throw $invalid('table is missing or invalid.');
        }
        $ref = $operation['ref'] ?? null;
        if ($ref !== null && (! is_string($ref) || mb_strlen($ref) > 64)) {
            throw $invalid('ref must be text of at most 64 characters.');
        }
        $id = null;
        $version = null;
        $key = null;
        $data = [];
        if ($op === 'create') {
            if (array_key_exists('idempotency_key', $operation) && $operation['idempotency_key'] !== null) {
                try {
                    $key = IdempotencyGuard::checkKey($operation['idempotency_key']);
                } catch (ProblemException) {
                    throw $invalid('idempotency_key is invalid.');
                }
            }
        } else {
            $rawId = $operation['id'] ?? null;
            if (! (is_int($rawId) || (is_string($rawId) && preg_match(self::KEY_PATTERN, $rawId) === 1))) {
                throw $invalid('id is missing or invalid.');
            }
            $id = (string) $rawId;
            $version = $operation['version'] ?? null;
            if ($version !== null && (! is_string($version) || preg_match(self::VERSION_PATTERN, $version) !== 1)) {
                throw $invalid('version is invalid.');
            }
        }
        if ($op !== 'delete') {
            $data = $operation['data'] ?? null;
            if (! is_array($data)) {
                throw $invalid('data must be an object.');
            }
        }

        return [
            'op' => $op,
            'table' => $table,
            'id' => $id,
            'version' => $version,
            'ref' => $ref,
            'idempotency_key' => $key,
            'data' => $data,
        ];
    }
}
