<?php

namespace Tarandaly\DataApi\Http;

use Illuminate\Http\Request;

/**
 * Reads JSON bodies from the raw request, so that the application's global middleware (trimming,
 * empty strings to null) never alter the values a client saves.
 */
final class RequestBody
{
    /**
     * The decoded body, which must be a JSON object.
     *
     * @return array<array-key, mixed>
     */
    public static function object(Request $request): array
    {
        $type = strtolower((string) $request->headers->get('Content-Type', ''));
        if (! str_starts_with($type, 'application/json') && ! preg_match('#^application/[a-z0-9.+-]+\+json#', $type)) {
            throw ProblemException::invalid('invalid_request', 'Send the body as JSON with Content-Type: application/json.');
        }
        $content = (string) $request->getContent();
        $body = json_decode($content, true, 64, JSON_BIGINT_AS_STRING);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($body) || (array_is_list($body) && $body !== [])) {
            throw ProblemException::invalid('invalid_request', 'The body is not a JSON object.');
        }

        return $body;
    }

    /**
     * The `data` member of a body: the values of a record.
     *
     * @param  array<array-key, mixed>  $body
     * @return array<array-key, mixed>
     */
    public static function data(array $body): array
    {
        $data = $body['data'] ?? null;
        if (! is_array($data)) {
            throw ProblemException::invalid('invalid_request', 'Put the values in a "data" object.');
        }

        return $data;
    }
}
