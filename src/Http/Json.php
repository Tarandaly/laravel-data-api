<?php

namespace Tarandaly\DataApi\Http;

use Illuminate\Http\JsonResponse;

/**
 * JSON answers of the API: UTF-8 as is, slashes unescaped, `1.0` kept as `1.0`.
 */
final class Json
{
    public const FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;

    /**
     * @param  array<array-key, mixed>  $body
     * @param  array<string, string>  $headers
     */
    public static function response(array $body, int $status = 200, array $headers = []): JsonResponse
    {
        return new JsonResponse($body, $status, $headers, self::FLAGS);
    }
}
