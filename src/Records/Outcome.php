<?php

namespace Tarandaly\DataApi\Records;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * The result of a write: what a single request answers, and what a batch reports for it.
 */
final class Outcome
{
    /**
     * @param  array<string, mixed>|null  $data  the record
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly ?array $data = null,
        public readonly array $headers = [],
        public readonly bool $replayed = false,
    ) {}

    /**
     * @param  array<string, mixed>  $record
     */
    public static function saved(int $status, array $record, ?string $location = null): self
    {
        $headers = ['ETag' => IfMatch::quote((string) $record['_version'])];
        if ($location !== null) {
            $headers['Location'] = $location;
        }

        return new self($status, $record, $headers);
    }

    public static function deleted(): self
    {
        return new self(204);
    }

    /**
     * An answer kept for an idempotency key.
     *
     * @param  array<array-key, mixed>  $stored
     */
    public static function fromStored(array $stored): self
    {
        $data = is_array($stored['data'] ?? null) ? $stored['data'] : null;
        $headers = [];
        foreach ((array) ($stored['headers'] ?? []) as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $headers[$name] = $value;
            }
        }

        /** @var array<string, mixed>|null $data */
        return new self((int) ($stored['status'] ?? 200), $data, $headers, true);
    }

    /** @return array{status: int, data: array<string, mixed>|null, headers: array<string, string>} */
    public function toStored(): array
    {
        return ['status' => $this->status, 'data' => $this->data, 'headers' => $this->headers];
    }

    /**
     * The result as a batch reports it.
     *
     * @return array<string, mixed>
     */
    public function toResult(?string $ref): array
    {
        $result = $ref !== null ? ['ref' => $ref] : [];
        $result['status'] = $this->status;
        if ($this->data !== null) {
            $result['data'] = $this->data;
        }

        return $result;
    }

    public function toResponse(): BaseResponse
    {
        $headers = $this->headers;
        if ($this->replayed) {
            $headers['Idempotent-Replayed'] = 'true';
        }
        if ($this->data === null) {
            return new Response('', $this->status, $headers);
        }

        return new JsonResponse(['data' => $this->data], $this->status, $headers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }
}
