<?php

namespace Tarandaly\DataApi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response as BaseResponse;
use Tarandaly\DataApi\Context;
use Tarandaly\DataApi\DataApi;
use Tarandaly\DataApi\Http\Json;
use Tarandaly\DataApi\Http\RequestBody;
use Tarandaly\DataApi\Records\IdempotencyGuard;
use Tarandaly\DataApi\Records\IfMatch;
use Tarandaly\DataApi\Records\ListQuery;
use Tarandaly\DataApi\Records\Operations;
use Tarandaly\DataApi\Records\Outcome;
use Tarandaly\DataApi\Records\RecordService;
use Tarandaly\DataApi\Records\Serializer;

/**
 * `/v1/tables/{table}/records`: list, read, create, update and delete (section 8).
 */
final class RecordController
{
    public function __construct(
        private readonly RecordService $records,
        private readonly Operations $operations,
        private readonly Serializer $serializer,
        private readonly DataApi $api,
    ) {}

    public function index(Request $request, string $table): JsonResponse
    {
        $context = Context::of($request);
        $resource = $this->records->resource($table, $context, 'read');
        /** @var array<string, mixed> $query */
        $query = $request->query();
        $list = new ListQuery($resource, $query, $this->api);
        $page = $list->run($resource->query($context));

        $data = [];
        foreach ($page['models'] as $model) {
            if ($resource->authorize('read', $model, $context)) {
                $data[] = $this->serializer->record($resource, $model, $list->only());
            }
        }
        $body = ['data' => $data, 'next_cursor' => $page['next_cursor'], 'has_more' => $page['has_more']];
        if ($page['total'] !== null) {
            $body['total'] = $page['total'];
        }

        return Json::response($body);
    }

    public function show(Request $request, string $table, string $id): BaseResponse
    {
        $context = Context::of($request);
        $resource = $this->records->resource($table, $context, 'read');
        $model = $this->records->find($resource, $id, $context);

        return Outcome::saved(200, $this->serializer->record($resource, $model))->toResponse();
    }

    public function store(Request $request, string $table): BaseResponse
    {
        $context = Context::of($request);
        $data = RequestBody::data(RequestBody::object($request));
        $key = $request->headers->get('Idempotency-Key');

        return $this->operations
            ->create($context, $table, $data, $key !== null ? IdempotencyGuard::checkKey($key) : null)
            ->toResponse();
    }

    public function update(Request $request, string $table, string $id): BaseResponse
    {
        $context = Context::of($request);
        $data = RequestBody::data(RequestBody::object($request));

        return $this->operations
            ->update($context, $table, $id, $data, IfMatch::parse($request->headers->get('If-Match')))
            ->toResponse();
    }

    public function destroy(Request $request, string $table, string $id): BaseResponse
    {
        $context = Context::of($request);

        return $this->operations
            ->delete($context, $table, $id, IfMatch::parse($request->headers->get('If-Match')))
            ->toResponse();
    }
}
