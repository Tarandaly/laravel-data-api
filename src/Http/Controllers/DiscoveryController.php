<?php

namespace Tarandaly\DataApi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Tarandaly\DataApi\Context;
use Tarandaly\DataApi\DataApi;
use Tarandaly\DataApi\Http\Json;

/**
 * `GET /v1`: what the server is and supports (section 5 of the specification).
 */
final class DiscoveryController
{
    public function __invoke(Request $request): JsonResponse
    {
        $context = Context::of($request);
        $perMinute = (int) config('tarandaly-data-api.rate_limit.per_minute', 120);
        $maxOperations = config('tarandaly-data-api.batch.max_operations');
        $expires = $context->token->expires_at;

        return Json::response([
            'protocol' => DataApi::PROTOCOL,
            'version' => DataApi::PROTOCOL_VERSION,
            'server' => [
                'name' => mb_substr((string) config('tarandaly-data-api.name', 'Laravel'), 0, 120),
                'software' => DataApi::PACKAGE,
                'software_version' => DataApi::version(),
                'time' => Carbon::now('UTC')->format('Y-m-d\TH:i:s\Z'),
            ],
            'token' => [
                'name' => $context->token->name,
                'abilities' => $context->abilities->all(),
                'expires_at' => $expires !== null ? Carbon::instance($expires)->setTimezone('UTC')->format('Y-m-d\TH:i:s\Z') : null,
            ],
            'capabilities' => [
                'records' => [
                    'max_limit' => self::maxLimit(),
                    'default_limit' => min(max(1, (int) config('tarandaly-data-api.pagination.default', 100)), self::maxLimit()),
                    'search' => true,
                    'count' => true,
                    'idempotency' => true,
                    'if_match_required' => (bool) config('tarandaly-data-api.require_if_match', false),
                ],
                'batch' => is_numeric($maxOperations) && (int) $maxOperations > 0
                    ? ['max_operations' => min((int) $maxOperations, 1000), 'atomic' => true]
                    : null,
                'changes' => [
                    'max_limit' => min(max(1, (int) config('tarandaly-data-api.changes.max_limit', 1000)), 10000),
                    'retention_days' => max(1, (int) config('tarandaly-data-api.changes.retention_days', 30)),
                    'not_modified' => true,
                ],
                'schema' => ['not_modified' => true],
            ],
            'limits' => [
                'max_request_bytes' => max(1, (int) config('tarandaly-data-api.max_request_kb', 1024)) * 1024,
                'rate_limit' => $perMinute > 0 ? ['requests' => $perMinute, 'per_seconds' => 60] : null,
            ],
        ]);
    }

    private static function maxLimit(): int
    {
        return min(max(1, (int) config('tarandaly-data-api.pagination.max', 500)), 10000);
    }
}
