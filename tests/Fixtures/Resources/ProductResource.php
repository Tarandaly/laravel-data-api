<?php

namespace Tarandaly\DataApi\Tests\Fixtures\Resources;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Tarandaly\DataApi\Context;
use Tarandaly\DataApi\Field;
use Tarandaly\DataApi\Resource;
use Tarandaly\DataApi\Tests\Fixtures\Models\Product;

final class ProductResource extends Resource
{
    protected static string $model = Product::class;

    protected static ?string $title = 'name';

    public function fields(): array
    {
        return [
            Field::text('name')->required()->searchable()->sortable(),
            Field::decimal('price', 2)->min(0)->default('0.00')->sortable()->filterable(),
        ];
    }

    public function creating(Model $record, array $values, Context $context): void
    {
        if ($values['name'] === 'explode') {
            throw new RuntimeException('Boom: secret internals at /var/www/app.php');
        }
    }
}
