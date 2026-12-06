<?php

namespace Tarandaly\DataApi\Tests\Fixtures\Resources;

use Tarandaly\DataApi\Field;
use Tarandaly\DataApi\Resource;
use Tarandaly\DataApi\Tests\Fixtures\Models\Country;

final class CountryResource extends Resource
{
    protected static string $model = Country::class;

    protected static ?string $title = 'name';

    protected static array $actions = ['read'];

    public function fields(): array
    {
        return [
            Field::text('name')->required()->searchable()->sortable()->filterable(),
            Field::text('code')->required()->max(2)->unique()->filterable(['eq', 'in']),
        ];
    }
}
