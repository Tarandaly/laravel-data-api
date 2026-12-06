<?php

namespace Tarandaly\DataApi\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tarandaly\DataApi\Http\ProblemException;

/**
 * Refuses plain HTTP, except from the computer itself to a loopback name (section 3). Behind a
 * proxy that ends TLS, Laravel's trusted proxies decide whether the request counts as secure.
 */
final class RequireHttps
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('tarandaly-data-api.require_https', true) && ! $request->secure() && ! self::isLoopback($request)) {
            throw ProblemException::make(403, 'https_required', 'Use an https:// address to reach this API.');
        }

        return $next($request);
    }

    public static function isLoopback(Request $request): bool
    {
        $ip = (string) $request->ip();
        $loopbackIp = $ip === '::1' || str_starts_with($ip, '127.') || str_starts_with(strtolower($ip), '::ffff:127.');
        $host = strtolower(trim($request->getHost(), '[]'));
        $loopbackHost = $host === 'localhost' || str_ends_with($host, '.localhost') || $host === '::1'
            || preg_match('/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/', $host) === 1;

        return $loopbackIp && $loopbackHost;
    }
}
