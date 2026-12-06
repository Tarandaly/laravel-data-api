<?php

use Tarandaly\DataApi\Auth\Abilities;
use Tarandaly\DataApi\DataApi;
use Tarandaly\DataApi\Field;
use Tarandaly\DataApi\FieldKind;
use Tarandaly\DataApi\Http\Middleware\PrepareResponse;
use Tarandaly\DataApi\Records\IfMatch;
use Tarandaly\DataApi\Records\LikeExpression;
use Tarandaly\DataApi\Records\Values;
use Tarandaly\DataApi\Resource;
use Tarandaly\DataApi\Tests\Fixtures\Models\Customer;
use Tarandaly\DataApi\Tests\Fixtures\Resources\CustomerResource;

it('normalizes and checks abilities', function () {
    expect(Abilities::normalize(['Customers', 'orders:write', '*:read', 'orders:write']))
        ->toBe(['customers:*', 'orders:write', '*:read']);

    expect(fn () => Abilities::normalize(['orders:drop']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Abilities::normalize([]))->toThrow(InvalidArgumentException::class);
});

it('grants what abilities say and nothing more', function () {
    $abilities = new Abilities(['customers:write', 'orders:read', '*:delete', 'not valid!']);

    expect($abilities->allows('customers', 'create'))->toBeTrue()
        ->and($abilities->allows('customers', 'update'))->toBeTrue()
        ->and($abilities->allows('customers', 'read'))->toBeFalse()
        ->and($abilities->allows('orders', 'read'))->toBeTrue()
        ->and($abilities->allows('orders', 'create'))->toBeFalse()
        ->and($abilities->allows('anything', 'delete'))->toBeTrue()
        ->and($abilities->all())->toBe(['customers:write', 'orders:read', '*:delete'])
        ->and((new Abilities(['*']))->allows('x', 'update'))->toBeTrue();
});

it('reads If-Match headers', function () {
    expect(IfMatch::parse(null))->toBeNull()
        ->and(IfMatch::parse(''))->toBeNull()
        ->and(IfMatch::parse('"abc"'))->toBe(['abc'])
        ->and(IfMatch::parse('W/"abc", "def" ,ghi'))->toBe(['abc', 'def', 'ghi'])
        ->and(IfMatch::matches(['*'], 'x'))->toBeTrue()
        ->and(IfMatch::matches(['a'], 'b'))->toBeFalse();
});

it('reads Accept-Encoding headers', function () {
    expect(PrepareResponse::acceptsGzip('gzip, deflate, br'))->toBeTrue()
        ->and(PrepareResponse::acceptsGzip('br;q=1.0, gzip;q=0.5'))->toBeTrue()
        ->and(PrepareResponse::acceptsGzip('gzip;q=0'))->toBeFalse()
        ->and(PrepareResponse::acceptsGzip('identity'))->toBeFalse()
        ->and(PrepareResponse::acceptsGzip('*'))->toBeTrue();
});

it('escapes LIKE wildcards', function () {
    expect(LikeExpression::escape('100%_off!'))->toBe('100!%!_off!!');
});

it('converts values to the wire format of their kind', function () {
    $decimal = Field::decimal('price', 2);
    expect(Values::toWire($decimal, '12.5'))->toBe('12.50')
        ->and(Values::toWire($decimal, 3))->toBe('3.00')
        ->and(Values::toWire($decimal, '0.125'))->toBe('0.13')
        ->and(Values::toWire(Field::date('d'), '2026-12-06 00:00:00'))->toBe('2026-12-06')
        ->and(Values::toWire(Field::dateTime('t'), '2026-12-06 10:00:00'))->toBe('2026-12-06T10:00:00Z')
        ->and(Values::toWire(Field::time('t'), '09:30'))->toBe('09:30:00')
        ->and(Values::toWire(Field::multiSelect('m', ['a' => 'A']), '["a","b"]'))->toBe(['a', 'b'])
        ->and(Values::toWire(Field::multiSelect('m', ['a' => 'A']), null))->toBe([])
        ->and(Values::toWire(Field::json('j'), '{"a":1}'))->toBe(['a' => 1])
        ->and(Values::toWire(Field::belongsTo('r', CustomerResource::class), '42'))->toBe(42)
        ->and(Values::toWire(Field::belongsTo('r', CustomerResource::class), 'ab', false))->toBe('ab')
        ->and(Values::toWire(Field::boolean('b'), 0))->toBeFalse()
        ->and(Values::toWire(Field::integer('i'), '7'))->toBe(7);
});

it('stores instants in the application time zone', function () {
    config(['app.timezone' => 'Africa/Cairo']);

    $stored = Values::toAttribute(Field::dateTime('t'), '2026-12-06T08:00:00Z', new Customer);

    expect($stored->format('Y-m-d H:i:s'))->toBe('2026-12-06 10:00:00');
});

it('checks field definitions', function () {
    expect(fn () => Field::text('bad name'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Field::text('_reserved'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Field::boolean('b')->filterable(['contains']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Field::select('s', [['value' => 'a', 'color' => '#ff0000']]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Field::longText('n')->format('html'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Field::dateTime('d')->role('deleted_at'))->toThrow(InvalidArgumentException::class);

    expect(Field::boolean('b')->filterable()->getFilterable())->toBe(FieldKind::Boolean->operators())
        ->and(Field::text('t')->readUsing(fn () => 'x')->sortable()->isSortable())->toBeFalse()
        ->and(Field::belongsTo('country_id', CustomerResource::class)->getLabel())->toBe('Country');
});

it('checks the configured resources when first used', function (array $resources, string $message) {
    config(['tarandaly-data-api.resources' => $resources]);

    expect(fn () => app(DataApi::class)->resources())->toThrow(InvalidArgumentException::class, $message);
})->with([
    'not a resource' => [[stdClass::class], 'is not a'],
    'same table twice' => [[CustomerResource::class, SecondCustomerResource::class], 'already used'],
    'relation to an unpublished resource' => [[OrphanResource::class], 'which is not published'],
    'select without options' => [[NoOptionsResource::class], 'needs options'],
]);

final class SecondCustomerResource extends Resource
{
    protected static string $model = Customer::class;

    public function fields(): array
    {
        return [Field::text('name')];
    }
}

final class OrphanResource extends Resource
{
    protected static string $model = Customer::class;

    protected static ?string $table = 'orphans';

    public function fields(): array
    {
        return [Field::belongsTo('country_id', CustomerResource::class)];
    }
}

final class NoOptionsResource extends Resource
{
    protected static string $model = Customer::class;

    protected static ?string $table = 'no_options';

    public function fields(): array
    {
        return [Field::select('status', [])];
    }
}
