<?php

namespace Tarandaly\DataApi\Records;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tarandaly\DataApi\Context;
use Tarandaly\DataApi\Http\ProblemException;

/**
 * Keeps the answer of each creation sent with an `Idempotency-Key`, per token, so that a client
 * repeating a request whose answer it did not receive gets the same answer instead of a second
 * record. The answer is stored in the same transaction as the record when both live on the same
 * database connection (the default), which makes creations exactly-once.
 */
final class IdempotencyGuard
{
    public const KEY_PATTERN = '/^[A-Za-z0-9._~:+\/=-]{1,128}$/';

    public static function checkKey(mixed $key): string
    {
        if (! is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1) {
            throw ProblemException::invalid('invalid_request', 'The idempotency key must have 1 to 128 letters, digits or ._~:+/=- characters.');
        }

        return $key;
    }

    /**
     * Fingerprint of a creation: the same key with another fingerprint is refused.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function fingerprint(string $table, array $data): string
    {
        return hash('sha256', (string) json_encode([$table, self::canonical($data)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** The kept answer for the key, if any. */
    public function find(Context $context, string $key, string $fingerprint): ?Outcome
    {
        $row = $this->query()->where('token_id', $context->token->id)->where('idempotency_key', $key)->first();
        if ($row === null) {
            return null;
        }
        $createdAt = Carbon::parse((string) $row->created_at, 'UTC');
        if ($createdAt->lt(Carbon::now('UTC')->subHours(max(1, (int) config('tarandaly-data-api.idempotency.ttl_hours', 24))))) {
            $this->query()->where('id', $row->id)->delete();

            return null;
        }
        if (! hash_equals((string) $row->request_hash, $fingerprint)) {
            throw ProblemException::make(422, 'idempotency_key_reused', 'This idempotency key was used for another request.');
        }
        $stored = json_decode((string) $row->response, true);

        return is_array($stored) ? Outcome::fromStored($stored) : null;
    }

    /**
     * Keeps the answer. Throws a UniqueConstraintViolationException when the same key was stored
     * meanwhile by a concurrent request.
     */
    public function store(Context $context, string $key, string $fingerprint, Outcome $outcome): void
    {
        $this->query()->insert([
            'token_id' => $context->token->id,
            'idempotency_key' => $key,
            'request_hash' => $fingerprint,
            'status' => $outcome->status,
            'response' => json_encode($outcome->toStored(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
            'created_at' => Carbon::now('UTC')->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Runs a creation once per key: returns the kept answer of an earlier run, or runs `$create`
     * (in a transaction on `$connection` with the stored answer, when the guard's table lives on
     * the same connection).
     *
     * @param  callable(): Outcome  $create
     */
    public function once(Context $context, string $key, string $fingerprint, ?string $connection, callable $create): Outcome
    {
        $kept = $this->find($context, $key, $fingerprint);
        if ($kept !== null) {
            return $kept;
        }
        $run = function () use ($context, $key, $fingerprint, $create): Outcome {
            $outcome = $create();
            $this->store($context, $key, $fingerprint, $outcome);

            return $outcome;
        };
        try {
            return $this->connectionName($connection) === $this->connectionName(config('tarandaly-data-api.connection'))
                ? DB::connection($connection)->transaction($run)
                : $run();
        } catch (UniqueConstraintViolationException $e) {
            if (! str_contains($e->getMessage(), $this->table())) {
                throw $e;
            }

            // A concurrent request with the same key won: answer what it answered.
            return $this->find($context, $key, $fingerprint)
                ?? throw ProblemException::make(409, 'request_in_progress', 'The same request is still running. Repeat it in a moment.');
        }
    }

    /** Removes the answers older than the configured time. */
    public function prune(): int
    {
        $cut = Carbon::now('UTC')->subHours(max(1, (int) config('tarandaly-data-api.idempotency.ttl_hours', 24)))->format('Y-m-d H:i:s');

        return $this->query()->where('created_at', '<', $cut)->delete();
    }

    private function query(): Builder
    {
        return DB::connection(config('tarandaly-data-api.connection'))->table($this->table());
    }

    private function table(): string
    {
        return (string) config('tarandaly-data-api.tables.idempotency', 'tarandaly_idempotency_keys');
    }

    private function connectionName(mixed $name): string
    {
        return is_string($name) && $name !== '' ? $name : (string) config('database.default');
    }

    /**
     * Sorts object members recursively, so that the same values in another order match.
     */
    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::canonical(...), $value);
    }
}
