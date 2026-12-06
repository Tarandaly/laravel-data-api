<?php

namespace Tarandaly\DataApi\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Headers every answer of the API carries (no caching, no type sniffing), and gzip compression of
 * larger answers when the client accepts it and nothing else compresses them already.
 */
final class PrepareResponse
{
    private const COMPRESS_FROM_BYTES = 1024;

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Vary', 'Authorization, Accept-Encoding', false);
        if ($this->shouldCompress($request, $response)) {
            $compressed = gzencode((string) $response->getContent(), 6);
            if ($compressed !== false) {
                $response->setContent($compressed);
                $response->headers->set('Content-Encoding', 'gzip');
                $response->headers->set('Content-Length', (string) strlen($compressed));
            }
        }

        return $response;
    }

    private function shouldCompress(Request $request, Response $response): bool
    {
        if (! config('tarandaly-data-api.compress', true) || ! function_exists('gzencode')) {
            return false;
        }
        if (filter_var(ini_get('zlib.output_compression'), FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }
        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse || $response->headers->has('Content-Encoding')) {
            return false;
        }
        if (! self::acceptsGzip((string) $request->headers->get('Accept-Encoding', ''))) {
            return false;
        }
        $content = $response->getContent();

        return is_string($content) && strlen($content) >= self::COMPRESS_FROM_BYTES;
    }

    /** `Accept-Encoding` lists gzip (or `*`) with a weight above zero. */
    public static function acceptsGzip(string $header): bool
    {
        foreach (explode(',', strtolower($header)) as $entry) {
            $parts = array_map('trim', explode(';', $entry));
            if (! in_array($parts[0], ['gzip', 'x-gzip', '*'], true)) {
                continue;
            }
            $weight = 1.0;
            foreach (array_slice($parts, 1) as $param) {
                if (str_starts_with($param, 'q=')) {
                    $weight = (float) substr($param, 2);
                }
            }
            if ($weight > 0) {
                return true;
            }
        }

        return false;
    }
}
