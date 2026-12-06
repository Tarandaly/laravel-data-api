<?php

namespace Tarandaly\DataApi\Http;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * Stops a request with a problem answer. Resources may throw it from their hooks, for example to
 * refuse a deletion: `throw ProblemException::conflict('The order is already shipped.')`.
 */
final class ProblemException extends RuntimeException
{
    public function __construct(public readonly Problem $problem)
    {
        parent::__construct($problem->detail ?? $problem->code, $problem->status);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, string>  $headers
     */
    public static function make(int $status, string $code, ?string $detail = null, array $extra = [], array $headers = []): self
    {
        return new self(Problem::make($status, $code, $detail, $extra, $headers));
    }

    public static function forbidden(?string $detail = null): self
    {
        return self::make(403, 'forbidden', $detail);
    }

    public static function notFound(): self
    {
        return self::make(404, 'not_found');
    }

    public static function conflict(string $detail): self
    {
        return self::make(409, 'conflict', $detail);
    }

    public static function invalid(string $code, string $detail): self
    {
        return self::make(400, $code, $detail);
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    public static function validation(array $errors): self
    {
        return new self(Problem::validation($errors));
    }

    /**
     * Client errors are expected: only server errors are reported to the logs.
     */
    public function report(): bool
    {
        return $this->problem->status < 500;
    }

    /** Laravel renders the exception as the problem itself. */
    public function render(): JsonResponse
    {
        return $this->problem->toResponse();
    }
}
