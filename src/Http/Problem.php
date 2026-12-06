<?php

namespace Tarandaly\DataApi\Http;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * An RFC 9457 problem with the machine-readable `code` of the Tarandaly Data API.
 */
final class Problem
{
    public const TYPE_BASE = 'https://github.com/Tarandaly/data-api-spec/blob/main/problems.md#';

    private const TITLES = [
        'invalid_request' => 'The request is invalid',
        'invalid_filter' => 'The filter is invalid',
        'invalid_sort' => 'The sort is invalid',
        'invalid_cursor' => 'The cursor is invalid',
        'unauthenticated' => 'A valid token is required',
        'forbidden' => 'This is not allowed',
        'https_required' => 'HTTPS is required',
        'not_found' => 'Not found',
        'method_not_allowed' => 'Method not allowed',
        'conflict' => 'The change conflicts with the current data',
        'idempotency_key_reused' => 'The idempotency key was used for another request',
        'request_in_progress' => 'The same request is still running',
        'version_mismatch' => 'The record changed',
        'cursor_expired' => 'The cursor expired',
        'payload_too_large' => 'The request is too large',
        'validation_failed' => 'Some values were refused',
        'failed_dependency' => 'Not applied because another operation failed',
        'precondition_required' => 'If-Match is required',
        'rate_limited' => 'Too many requests',
        'server_error' => 'The server failed',
        'unavailable' => 'The server is unavailable',
    ];

    /**
     * @param  array<string, mixed>  $extra  more members (`errors`, `current`...)
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly int $status,
        public readonly string $code,
        public readonly ?string $detail = null,
        public readonly array $extra = [],
        public readonly array $headers = [],
    ) {}

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, string>  $headers
     */
    public static function make(int $status, string $code, ?string $detail = null, array $extra = [], array $headers = []): self
    {
        return new self($status, $code, $detail, $extra, $headers);
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    public static function validation(array $errors): self
    {
        $first = null;
        foreach ($errors as $messages) {
            $first = $messages[0] ?? null;
            if ($first !== null) {
                break;
            }
        }

        return new self(422, 'validation_failed', $first, ['errors' => $errors]);
    }

    public static function fromThrowable(Throwable $e): self
    {
        return match (true) {
            $e instanceof ProblemException => $e->problem,
            $e instanceof ValidationException => self::validation(array_map('array_values', $e->errors())),
            $e instanceof AuthenticationException => self::unauthenticated(),
            $e instanceof AuthorizationException => new self(403, 'forbidden', $e->getMessage() !== 'This action is unauthorized.' ? $e->getMessage() : null),
            $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => new self(404, 'not_found'),
            $e instanceof MethodNotAllowedHttpException => new self(405, 'method_not_allowed', null, [], array_filter(['Allow' => $e->getHeaders()['Allow'] ?? null])),
            $e instanceof ThrottleRequestsException => new self(429, 'rate_limited', null, [], self::stringHeaders($e->getHeaders())),
            $e instanceof PostTooLargeException => new self(413, 'payload_too_large'),
            $e instanceof HttpExceptionInterface => self::fromHttpStatus($e->getStatusCode(), self::stringHeaders($e->getHeaders())),
            default => new self(500, 'server_error'),
        };
    }

    public static function unauthenticated(): self
    {
        return new self(401, 'unauthenticated', null, [], ['WWW-Authenticate' => 'Bearer realm="tarandaly", error="invalid_token"']);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private static function fromHttpStatus(int $status, array $headers): self
    {
        $code = match ($status) {
            400 => 'invalid_request',
            401 => 'unauthenticated',
            403 => 'forbidden',
            404 => 'not_found',
            405 => 'method_not_allowed',
            409 => 'conflict',
            413 => 'payload_too_large',
            429 => 'rate_limited',
            503 => 'unavailable',
            default => $status >= 500 ? 'server_error' : 'invalid_request',
        };

        return new self($status, $code, null, [], $headers);
    }

    /**
     * @param  array<array-key, mixed>  $headers
     * @return array<string, string>
     */
    private static function stringHeaders(array $headers): array
    {
        $out = [];
        foreach ($headers as $name => $value) {
            if (is_string($name) && (is_string($value) || is_int($value))) {
                $out[$name] = (string) $value;
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $body = [
            'type' => self::TYPE_BASE.$this->code,
            'title' => self::TITLES[$this->code] ?? 'Error',
            'status' => $this->status,
            'code' => $this->code,
        ];
        if ($this->detail !== null && $this->detail !== '') {
            $body['detail'] = mb_substr($this->detail, 0, 2000);
        }

        return $body + $this->extra;
    }

    public function toResponse(): JsonResponse
    {
        $response = new JsonResponse($this->toArray(), $this->status, $this->headers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $response->headers->set('Content-Type', 'application/problem+json');
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
