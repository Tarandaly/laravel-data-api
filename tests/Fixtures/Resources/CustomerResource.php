<?php

namespace Tarandaly\DataApi\Tests\Fixtures\Resources;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Tarandaly\DataApi\Context;
use Tarandaly\DataApi\Field;
use Tarandaly\DataApi\Http\ProblemException;
use Tarandaly\DataApi\Resource;
use Tarandaly\DataApi\Tests\Fixtures\Models\Customer;

final class CustomerResource extends Resource
{
    protected static string $model = Customer::class;

    protected static ?string $label = 'Customers';

    protected static ?string $description = 'People who buy from the shop.';

    protected static ?string $title = 'name';

    public function fields(): array
    {
        return [
            Field::text('name')->required()->max(120)->searchable()->sortable()->filterable(),
            Field::email('email')->unique()->searchable()->filterable(),
            Field::phone('phone'),
            Field::select('status', [
                ['value' => 'active', 'label' => 'Active', 'color' => 'green'],
                ['value' => 'blocked', 'label' => 'Blocked', 'color' => 'red'],
            ])->default('active')->sortable()->filterable(),
            Field::multiSelect('tags', ['vip' => 'VIP', 'wholesale' => 'Wholesale', 'new' => 'New'])->filterable(),
            Field::decimal('balance', 2)->min(0)->default('0.00')->sortable()->filterable(),
            Field::date('birthday')->sortable()->filterable(),
            Field::time('opens_at'),
            Field::dateTime('last_visit_at')->sortable()->filterable(),
            Field::longText('notes')->format('markdown'),
            Field::boolean('active')->default(true)->filterable(),
            Field::belongsTo('country_id', CountryResource::class)->filterable(),
            Field::text('summary')->readUsing(fn (Model $c) => $c->getAttribute('name').' ('.$c->getAttribute('status').')'),
            Field::dateTime('created_at')->readOnly()->role('created_at')->sortable(),
            Field::dateTime('updated_at')->readOnly()->role('updated_at')->sortable(),
        ];
    }

    public function scope(Builder $query, Context $context): void
    {
        $query->where('archived', false);
        if ($context->tenant() !== null) {
            $query->where('team_id', (int) $context->tenant());
        }
    }

    public function tenant(Model $record): ?string
    {
        return (string) $record->getAttribute('team_id');
    }

    public function creating(Model $record, array $values, Context $context): void
    {
        $record->setAttribute('team_id', (int) ($context->tenant() ?? 1));
    }

    public function deleting(Model $record, Context $context): void
    {
        if ((float) $record->getAttribute('balance') > 0) {
            throw ProblemException::conflict('A customer who still owes money cannot be deleted.');
        }
    }
}
