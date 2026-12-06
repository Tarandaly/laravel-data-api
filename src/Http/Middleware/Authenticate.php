<?php

namespace Tarandaly\DataApi\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Tarandaly\DataApi\Auth\TokenManager;
use Tarandaly\DataApi\Context;
use Tarandaly\DataApi\Http\Problem;
use Tarandaly\DataApi\Http\ProblemException;
use Throwable;

/**
 * Checks the bearer token, limits the rate of requests (per token, and per address for requests
 * without a valid token) and attaches the request's Context.
 */
final class Authenticate
{
    public function __construct(
        private readonly TokenManager $tokens,
        private readonly RateLimiter $limiter,
        private readonly AuthFactory $auth,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $plain = $this->bearer($request);
        $token = $plain !== null ? $this->tokens->find($plain) : null;
        if ($token === null) {
            $this->limit('tarandaly-data-api:address:'.sha1((string) $request->ip()), (int) config('tarandaly-data-api.rate_limit.unauthenticated_per_minute', 30));
            throw new ProblemException(Problem::unauthenticated());
        }

        $perMinute = (int) config('tarandaly-data-api.rate_limit.per_minute', 120);
        $remaining = $this->limit('tarandaly-data-api:token:'.$token->id, $perMinute);

        $user = $this->tokens->userOf($token);
        if ($token->user_id !== null && $user === null) {
            // The user the token acts as no longer exists.
            throw new ProblemException(Problem::unauthenticated());
        }
        if ($user !== null) {
            try {
                $this->auth->guard()->setUser($user);
            } catch (Throwable) {
                // A guard that cannot hold a user: policies still receive it from the context.
            }
        }
        $request->attributes->set(Context::class, new Context($token, $user, $request));
        $this->tokens->touch($token);

        /** @var Response $response */
        $response = $next($request);
        if ($perMinute > 0) {
            $response->headers->set('X-RateLimit-Limit', (string) $perMinute);
            $response->headers->set('X-RateLimit-Remaining', (string) $remaining);
        }

        return $response;
    }

    private function bearer(Request $request): ?string
    {
        $header = (string) $request->headers->get('Authorization', '');
        if (preg_match('/^Bearer[ \t]+([A-Za-z0-9._~+\/=-]{1,200})[ \t]*$/i', $header, $m) !== 1) {
            return null;
        }

        return $m[1];
    }

    /**
     * Counts a request against `$key`; refuses it with 429 over `$perMinute` (0 means no limit).
     *
     * @return int the requests still allowed in the current minute
     */
    private function limit(string $key, int $perMinute): int
    {
        if ($perMinute <= 0) {
            return PHP_INT_MAX;
        }
        if ($this->limiter->tooManyAttempts($key, $perMinute)) {
            $retry = max(1, $this->limiter->availableIn($key));
            throw ProblemException::make(429, 'rate_limited', "Too many requests. Wait {$retry} seconds.", [], [
                'Retry-After' => (string) $retry,
                'X-RateLimit-Limit' => (string) $perMinute,
                'X-RateLimit-Remaining' => '0',
            ]);
        }
        $this->limiter->hit($key, 60);

        return max(0, $perMinute - $this->limiter->attempts($key));
    }
}
