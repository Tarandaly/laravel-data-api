<?php

use Tarandaly\DataApi\Tests\Fixtures\Models\Country;
use Tarandaly\DataApi\Tests\Fixtures\Models\Customer;

beforeEach(function () {
    $egypt = Country::query()->create(['name' => 'Egypt', 'code' => 'EG']);
    $jordan = Country::query()->create(['name' => 'Jordan', 'code' => 'JO']);
    $rows = [
        ['name' => 'Mona Adel', 'email' => 'mona@example.com', 'status' => 'active', 'balance' => '1250.50', 'birthday' => '1994-05-17', 'tags' => ['vip'], 'country_id' => $egypt->id],
        ['name' => 'Omar Hany', 'email' => 'omar@example.com', 'status' => 'blocked', 'balance' => '0', 'birthday' => '1988-01-02', 'tags' => ['wholesale', 'vip'], 'country_id' => $jordan->id],
        ['name' => 'Salma Nabil', 'email' => null, 'status' => 'active', 'balance' => '75.25', 'birthday' => null, 'tags' => [], 'country_id' => null],
        ['name' => '100% Cotton Ltd', 'email' => 'sales@cotton.example', 'status' => 'active', 'balance' => '10', 'birthday' => '2001-12-30', 'tags' => ['new'], 'country_id' => $egypt->id],
        ['name' => 'Hidden Archive', 'email' => 'old@example.com', 'status' => 'active', 'balance' => '0', 'archived' => true],
        ['name' => 'Other Team', 'email' => 'other@example.com', 'status' => 'active', 'balance' => '0', 'team_id' => 2],
    ];
    foreach ($rows as $row) {
        Customer::query()->create($row);
    }
});

function names($response): array
{
    return collect($response->json('data'))->pluck('name')->all();
}

function customerId(string $name): int
{
    return (int) Customer::query()->where('name', $name)->value('id');
}

it('lists records in key order with their versions', function () {
    $response = $this->getJson($this->api('tables/customers/records'), $this->bearer())->assertOk();

    expect(names($response))->toBe(['Mona Adel', 'Omar Hany', 'Salma Nabil', '100% Cotton Ltd', 'Other Team'])
        ->and($response->json('next_cursor'))->toBeNull()
        ->and($response->json('has_more'))->toBeFalse();

    $mona = $response->json('data.0');
    expect($mona)->toMatchArray([
        'id' => customerId('Mona Adel'),
        'name' => 'Mona Adel',
        'status' => 'active',
        'tags' => ['vip'],
        'balance' => '1250.50',
        'birthday' => '1994-05-17',
        'active' => true,
        'country_id' => Country::query()->where('code', 'EG')->value('id'),
        'summary' => 'Mona Adel (active)',
        'notes' => null,
    ])
        ->and($mona['_version'])->toMatch('/^[0-9a-f]{20}$/')
        ->and($mona['created_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/')
        ->and($mona)->not->toHaveKeys(['secret_note', 'team_id', 'archived']);
});

it('pages with a cursor until the end', function () {
    $token = $this->token();
    $first = $this->getJson($this->api('tables/customers/records?limit=2'), $this->bearer($token))->assertOk();
    expect(names($first))->toBe(['Mona Adel', 'Omar Hany'])->and($first->json('has_more'))->toBeTrue();

    $second = $this->getJson($this->api('tables/customers/records?limit=2&cursor='.$first->json('next_cursor')), $this->bearer($token));
    expect(names($second))->toBe(['Salma Nabil', '100% Cotton Ltd']);

    $third = $this->getJson($this->api('tables/customers/records?limit=2&cursor='.$second->json('next_cursor')), $this->bearer($token));
    expect(names($third))->toBe(['Other Team'])->and($third->json('next_cursor'))->toBeNull();
});

it('caps the page size', function () {
    config(['tarandaly-data-api.pagination.max' => 2]);

    $response = $this->getJson($this->api('tables/customers/records?limit=1000'), $this->bearer());
    expect($response->json('data'))->toHaveCount(2);
});

it('filters on declared fields', function (string $query, array $expected) {
    $query = str_replace('{egypt}', (string) Country::query()->where('code', 'EG')->value('id'), $query);
    $response = $this->getJson($this->api('tables/customers/records?'.$query), $this->bearer())->assertOk();

    expect(names($response))->toBe($expected);
})->with([
    'eq shorthand' => ['filter[status]=blocked', ['Omar Hany']],
    'neq includes empty' => ['filter[country_id][neq]={egypt}', ['Omar Hany', 'Salma Nabil', 'Other Team']],
    'contains, any case' => ['filter[name][contains]=ADEL', ['Mona Adel']],
    'starts_with' => ['filter[name][starts_with]=sal', ['Salma Nabil']],
    'ends_with' => ['filter[email][ends_with]=.example', ['100% Cotton Ltd']],
    'in' => ['filter[status][in]=blocked,unknown', ['Omar Hany']],
    'not_in' => ['filter[country_id][not_in]={egypt}', ['Omar Hany', 'Salma Nabil', 'Other Team']],
    'gt on decimals' => ['filter[balance][gt]=50', ['Mona Adel', 'Salma Nabil']],
    'between dates' => ['filter[birthday][between]=1990-01-01,2001-12-30', ['Mona Adel', '100% Cotton Ltd']],
    'empty' => ['filter[email][empty]=1', ['Salma Nabil']],
    'not_empty' => ['filter[birthday][not_empty]=1', ['Mona Adel', 'Omar Hany', '100% Cotton Ltd']],
    'multi-select contains' => ['filter[tags][contains]=vip', ['Mona Adel', 'Omar Hany']],
    'boolean' => ['filter[active]=true', ['Mona Adel', 'Omar Hany', 'Salma Nabil', '100% Cotton Ltd', 'Other Team']],
    'several filters' => ['filter[status]=active&filter[balance][lte]=75.25', ['Salma Nabil', '100% Cotton Ltd', 'Other Team']],
]);

it('treats filter values as values, never as SQL', function () {
    $response = $this->getJson($this->api('tables/customers/records?filter[name][eq]='.urlencode("' OR 1=1 --")), $this->bearer());

    $response->assertOk();
    expect($response->json('data'))->toBe([]);
});

it('searches searchable fields with wildcards taken literally', function () {
    $token = $this->token();

    expect(names($this->getJson($this->api('tables/customers/records?search=MONA'), $this->bearer($token))))->toBe(['Mona Adel'])
        ->and(names($this->getJson($this->api('tables/customers/records?search=example.com'), $this->bearer($token))))->toBe(['Mona Adel', 'Omar Hany', 'Other Team'])
        ->and(names($this->getJson($this->api('tables/customers/records?search='.urlencode('100%')), $this->bearer($token))))->toBe(['100% Cotton Ltd'])
        ->and(names($this->getJson($this->api('tables/customers/records?search='.urlencode('%')), $this->bearer($token))))->toBe(['100% Cotton Ltd'])
        ->and(names($this->getJson($this->api('tables/customers/records?search=_'), $this->bearer($token))))->toBe([]);
});

it('sorts on sortable fields and pages sorted lists', function () {
    $token = $this->token();
    $first = $this->getJson($this->api('tables/customers/records?sort=-balance,name&limit=3'), $this->bearer($token))->assertOk();
    expect(names($first))->toBe(['Mona Adel', 'Salma Nabil', '100% Cotton Ltd']);

    $second = $this->getJson($this->api('tables/customers/records?sort=-balance,name&limit=3&cursor='.$first->json('next_cursor')), $this->bearer($token));
    expect(names($second))->toBe(['Omar Hany', 'Other Team'])->and($second->json('has_more'))->toBeFalse();

    // A cursor belongs to the query it was made for.
    $this->getJson($this->api('tables/customers/records?sort=name&limit=3&cursor='.$first->json('next_cursor')), $this->bearer($token))
        ->assertStatus(400)
        ->assertJsonPath('code', 'invalid_cursor');
});

it('returns only the asked fields, or keys and versions only', function () {
    $token = $this->token();

    $some = $this->getJson($this->api('tables/customers/records?fields=name,status&limit=1'), $this->bearer($token))->json('data.0');
    expect(array_keys($some))->toBe(['id', '_version', 'name', 'status']);

    $none = $this->getJson($this->api('tables/customers/records?fields=&limit=1'), $this->bearer($token))->json('data.0');
    expect(array_keys($none))->toBe(['id', '_version']);
});

it('counts the matching records when asked', function () {
    $response = $this->getJson($this->api('tables/customers/records?count=true&limit=1&filter[status]=active'), $this->bearer());

    expect($response->json('total'))->toBe(4)->and($response->json('data'))->toHaveCount(1);
});

it('refuses what the fields do not declare', function (string $query, string $code) {
    $this->getJson($this->api('tables/customers/records?'.$query), $this->bearer())
        ->assertStatus(400)
        ->assertJsonPath('code', $code);
})->with([
    'filter on an unlisted column' => ['filter[secret_note]=x', 'invalid_filter'],
    'filter on a field that is not filterable' => ['filter[phone]=1', 'invalid_filter'],
    'operator the field does not offer' => ['filter[status][gt]=a', 'invalid_filter'],
    'value of the wrong kind' => ['filter[balance][gt]=abc', 'invalid_filter'],
    'relation value of the wrong type' => ['filter[country_id]=EG', 'invalid_filter'],
    'relation value past 64 bits' => ['filter[country_id][in]=1,9223372036854775808', 'invalid_filter'],
    'between with one value' => ['filter[balance][between]=1', 'invalid_filter'],
    'sort on a field that is not sortable' => ['sort=phone', 'invalid_sort'],
    'sort injection' => ['sort='.urlencode('name;drop table customers'), 'invalid_sort'],
    'unknown field in fields' => ['fields=name,secret_note', 'invalid_request'],
    'zero limit' => ['limit=0', 'invalid_request'],
    'forged cursor' => ['cursor=abc', 'invalid_cursor'],
]);

it('keeps records outside the resource scope out of reach', function () {
    $tenant = $this->token(tenant: '2');

    expect(names($this->getJson($this->api('tables/customers/records'), $this->bearer($tenant))))->toBe(['Other Team']);
    $this->getJson($this->api('tables/customers/records/'.customerId('Mona Adel')), $this->bearer($tenant))->assertStatus(404);
    // Archived records are outside the scope for everyone.
    $this->getJson($this->api('tables/customers/records/'.customerId('Hidden Archive')), $this->bearer())->assertStatus(404);
});

it('reads one record with its version as ETag', function () {
    $response = $this->getJson($this->api('tables/customers/records/'.customerId('Omar Hany')), $this->bearer())->assertOk();

    expect($response->json('data.name'))->toBe('Omar Hany')
        ->and($response->headers->get('ETag'))->toBe('"'.$response->json('data._version').'"');
    $this->getJson($this->api('tables/customers/records/'.(Customer::query()->max('id') + 1)), $this->bearer())->assertStatus(404)->assertJsonPath('code', 'not_found');
    $this->getJson($this->api('tables/customers/records/abc'), $this->bearer())->assertStatus(404);
    $this->getJson($this->api('tables/customers/records/9223372036854775808'), $this->bearer())->assertStatus(404);
    $this->getJson($this->api('tables/products/records/not-a-uuid'), $this->bearer())->assertStatus(404);
});

it('hides tables a token cannot read', function () {
    $token = $this->token(['customers:read']);

    $this->getJson($this->api('tables/countries/records'), $this->bearer($token))->assertStatus(404);
    $this->getJson($this->api('tables/unknown/records'), $this->bearer($token))->assertStatus(404);
});

it('changes the version whenever a published value changes', function () {
    $token = $this->token();
    $mona = customerId('Mona Adel');
    $before = $this->getJson($this->api('tables/customers/records/'.$mona), $this->bearer($token))->json('data._version');

    Customer::query()->whereKey($mona)->update(['secret_note' => 'not published']);
    $same = $this->getJson($this->api('tables/customers/records/'.$mona), $this->bearer($token))->json('data._version');

    Customer::query()->whereKey($mona)->update(['phone' => '+20 100 000 0000']);
    $after = $this->getJson($this->api('tables/customers/records/'.$mona), $this->bearer($token))->json('data._version');

    expect($same)->toBe($before)->and($after)->not->toBe($before);
});
