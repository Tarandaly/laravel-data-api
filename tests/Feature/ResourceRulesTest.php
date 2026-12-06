<?php

use Illuminate\Database\Eloquent\Model;
use Tarandaly\DataApi\Context;
use Tarandaly\DataApi\Field;
use Tarandaly\DataApi\Resource;
use Tarandaly\DataApi\Tests\Fixtures\Models\Country;
use Tarandaly\DataApi\Tests\Fixtures\Models\Customer;
use Tarandaly\DataApi\Tests\Fixtures\Resources\CountryResource;

beforeEach(function () {
    config(['tarandaly-data-api.resources' => [CountryResource::class, RuledCustomerResource::class]]);
    RuledCustomerResource::$reached = [];
    Country::query()->create(['name' => 'Egypt', 'code' => 'EG']);
    Country::query()->create(['name' => 'Closed', 'code' => 'XX']);
});

function ruledCustomers(string $path = ''): string
{
    return '/tarandaly/v1/tables/customers/records'.($path === '' ? '' : '/'.$path);
}

it('adds the rules of the resource to the rules of each field', function (array $data, string $field, int $messages) {
    $this->postJson(ruledCustomers(), ['data' => $data + ['name' => 'Eve']], $this->bearer())
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonCount($messages, "errors.{$field}");

    expect(Customer::query()->count())->toBe(0);
})->with([
    'a rule of the resource' => [['name' => 'Nobody'], 'name', 1],
    'a rule given after a pipe' => [['name' => 'Anybody'], 'name', 1],
    'the field limit still applies' => [['name' => str_repeat('a', 121)], 'name', 1],
    'the field is still required' => [['name' => null], 'name', 1],
    'a rule of the resource on another field' => [['email' => 'eve@other.test'], 'email', 1],
    'both lists run' => [['email' => 'not an email'], 'email', 2],
    'a rule of the resource on list items' => [['tags' => ['wholesale']], 'tags', 1],
    'the options of list items still apply' => [['tags' => ['nope']], 'tags', 1],
]);

it('accepts values that pass both lists', function () {
    $this->postJson(ruledCustomers(), ['data' => [
        'name' => 'Eve',
        'email' => 'eve@example.com',
        'tags' => ['vip'],
        'country_id' => Country::query()->where('code', 'EG')->value('id'),
    ]], $this->bearer())->assertStatus(201);

    expect(RuledCustomerResource::$reached)->toBe([Country::query()->where('code', 'EG')->value('id')]);
});

it('checks a related record before the rules of the resource', function (mixed $value) {
    $this->postJson(ruledCustomers(), ['data' => ['name' => 'Eve', 'country_id' => $value]], $this->bearer())
        ->assertStatus(422)
        ->assertJsonCount(1, 'errors.country_id');

    expect(RuledCustomerResource::$reached)->toBe([]);
})->with([
    'a value of the wrong type' => ['EG'],
    'a record that does not exist' => [999999999],
]);

it('lets the rules of the resource refuse a related record that exists', function () {
    $closed = Country::query()->where('code', 'XX')->value('id');

    $this->postJson(ruledCustomers(), ['data' => ['name' => 'Eve', 'country_id' => $closed]], $this->bearer())
        ->assertStatus(422)
        ->assertJsonPath('errors.country_id', ['New customers cannot be added in this country.']);

    expect(RuledCustomerResource::$reached)->toBe([$closed]);
});

it('applies the rules of the resource to the fields an update gives', function () {
    $token = $this->token();
    $id = $this->postJson(ruledCustomers(), ['data' => ['name' => 'Eve']], $this->bearer($token))->json('data.id');

    $this->patchJson(ruledCustomers((string) $id), ['data' => ['name' => 'Nobody']], $this->bearer($token))
        ->assertStatus(422)
        ->assertJsonCount(1, 'errors.name');
    $this->patchJson(ruledCustomers((string) $id), ['data' => ['name' => str_repeat('a', 121)]], $this->bearer($token))
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed');
    $this->patchJson(ruledCustomers((string) $id), ['data' => ['email' => 'eve@example.com']], $this->bearer($token))
        ->assertOk()
        ->assertJsonPath('data.name', 'Eve');
});

final class RuledCustomerResource extends Resource
{
    protected static string $model = Customer::class;

    protected static ?string $title = 'name';

    /** @var list<mixed> the values the resource's own relation rule saw */
    public static array $reached = [];

    public function fields(): array
    {
        return [
            Field::text('name')->required()->max(120),
            Field::email('email'),
            Field::multiSelect('tags', ['vip' => 'VIP', 'wholesale' => 'Wholesale']),
            Field::belongsTo('country_id', CountryResource::class),
        ];
    }

    public function rules(Context $context, ?Model $record): array
    {
        return [
            'name' => 'not_in:Nobody|not_in:Anybody',
            'email' => ['ends_with:@example.com'],
            'tags.*' => ['not_in:wholesale'],
            'country_id' => function (string $attribute, mixed $value, Closure $fail): void {
                self::$reached[] = $value;
                if (Country::query()->whereKey($value)->value('code') === 'XX') {
                    $fail('New customers cannot be added in this country.');
                }
            },
        ];
    }
}
