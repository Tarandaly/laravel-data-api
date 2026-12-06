<?php

namespace Tarandaly\DataApi\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;
use Tarandaly\DataApi\Changes\ChangeFeed;
use Tarandaly\DataApi\Context;
use Tarandaly\DataApi\DataApi;
use Tarandaly\DataApi\Http\Json;
use Tarandaly\DataApi\Http\ProblemException;
use Tarandaly\DataApi\Records\IfMatch;

/**
 * `GET /v1/changes`: the change feed (section 11 of the specification).
 */
final class ChangeController
{
    public function __invoke(Request $request, ChangeFeed $feed, DataApi $api): BaseResponse
    {
        $context = Context::of($request);
        $tables = $this->tables($request->query('tables'), array_keys($api->readable($context)));
        $limit = $this->limit($request->query('limit'));
        $include = $request->query('include') ?? 'records';
        if (! in_array($include, ['records', 'none'], true)) {
            throw ProblemException::invalid('invalid_request', 'The include parameter is records or none.');
        }
        $since = ChangeFeed::parseCursor($request->query('since'));

        if ($since === null) {
            $position = (string) $feed->horizon();

            return Json::response(['changes' => [], 'next_cursor' => $position, 'has_more' => false], 200, ['ETag' => IfMatch::quote($position)]);
        }

        $page = $feed->read($context, $since, $tables, $limit, $include === 'records');
        $etag = IfMatch::quote($page['next_cursor']);
        if ($page['changes'] === [] && ! $page['has_more']) {
            $seen = IfMatch::parse($request->headers->get('If-None-Match'));
            if ($seen !== null && in_array($page['next_cursor'], $seen, true)) {
                return new Response('', 304, ['ETag' => $etag]);
            }
        }

        return Json::response($page, 200, ['ETag' => $etag]);
    }

    /**
     * @param  list<string>  $readable
     * @return list<string>
     */
    private function tables(mixed $param, array $readable): array
    {
        if ($param === null || $param === '') {
            return $readable;
        }
        if (! is_string($param) || strlen($param) > 4096) {
            throw ProblemException::invalid('invalid_request', 'Write the tables as a comma-separated list.');
        }
        $tables = [];
        foreach (explode(',', $param) as $name) {
            $name = trim($name);
            if ($name === '') {
                continue;
            }
            if (! in_array($name, $readable, true)) {
                // Unknown and unreadable tables look the same.
                throw ProblemException::invalid('invalid_request', 'Unknown table ['.mb_substr($name, 0, 64).'].');
            }
            $tables[] = $name;
        }

        return array_values(array_unique($tables));
    }

    private function limit(mixed $param): int
    {
        $max = min(max(1, (int) config('tarandaly-data-api.changes.max_limit', 1000)), 10000);
        if ($param === null || $param === '') {
            return $max;
        }
        if (! is_string($param) || filter_var($param, FILTER_VALIDATE_INT) === false || (int) $param < 1) {
            throw ProblemException::invalid('invalid_request', 'The limit must be a positive whole number.');
        }

        return min((int) $param, $max);
    }
}
