<?php

namespace Tarandaly\DataApi\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;
use Tarandaly\DataApi\Context;
use Tarandaly\DataApi\Http\Json;
use Tarandaly\DataApi\Records\IfMatch;
use Tarandaly\DataApi\Schema\SchemaBuilder;

/**
 * `GET /v1/schema`: the tables the token can read (section 6 of the specification).
 */
final class SchemaController
{
    public function __invoke(Request $request, SchemaBuilder $builder): BaseResponse
    {
        $schema = $builder->build(Context::of($request));
        $etag = IfMatch::quote($schema['version']);
        $seen = IfMatch::parse($request->headers->get('If-None-Match'));
        if ($seen !== null && in_array($schema['version'], $seen, true)) {
            return new Response('', 304, ['ETag' => $etag]);
        }

        return Json::response($schema, 200, ['ETag' => $etag]);
    }
}
