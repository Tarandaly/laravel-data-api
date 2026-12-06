<?php

namespace Tarandaly\DataApi\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tarandaly\DataApi\Http\ProblemException;

/**
 * Refuses bodies larger than `max_request_kb` (413 payload_too_large).
 */
final class LimitRequestSize
{
    public function handle(Request $request, Closure $next): Response
    {
        $max = max(1, (int) config('tarandaly-data-api.max_request_kb', 1024)) * 1024;
        $declared = $request->headers->get('Content-Length');
        if (($declared !== null && is_numeric($declared) && (int) $declared > $max)
            || strlen((string) $request->getContent()) > $max) {
            throw ProblemException::make(413, 'payload_too_large', 'The request is larger than '.intdiv($max, 1024).' KB.');
        }

        return $next($request);
    }
}
