<?php

namespace Tarandaly\DataApi\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static array<string, \Tarandaly\DataApi\Resource> resources()
 * @method static \Tarandaly\DataApi\Resource|null resource(string $table)
 * @method static \Tarandaly\DataApi\Resource|null resourceForModel(\Illuminate\Database\Eloquent\Model|string $model)
 * @method static void recordChange(\Illuminate\Database\Eloquent\Model|string $resource, int|string|null $key = null, string $op = 'upsert', ?string $tenant = null)
 * @method static mixed withoutRecording(callable $callback)
 *
 * @see \Tarandaly\DataApi\DataApi
 */
final class DataApi extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Tarandaly\DataApi\DataApi::class;
    }
}
