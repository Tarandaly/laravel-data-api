<?php

use Illuminate\Support\Facades\DB;
use Tarandaly\DataApi\Tests\Fixtures\Models\Country;
use Tarandaly\DataApi\Tests\Fixtures\Models\Customer;
use Tarandaly\DataApi\Tests\Fixtures\Models\Product;
use Tarandaly\DataApi\Tests\Fixtures\Models\User;

beforeEach(function () {
    Country::query()->create(['name' => 'Egypt', 'code' => 'EG']);
});

function customers(string $path = ''): string
{
    return '/tarandaly/v1/tables/customers/records'.($path === '' ? '' : '/'.$path);
}

it('creates a record and answers it with its version and address', function () {
    $response = $this->postJson(customers(), ['data' => [
        'name' => 'Salma Nabil',
        'email' => 'salma@example.com',
        'tags' => ['vip', 'new'],
        'balance' => '12.5',
        'birthday' => '1999-03-04',
        'opens_at' => '09:30',
        'last_visit_at' => '2026-12-06T10:15:00+02:00',
        'country_id' => Country::query()->value('id'),
        'notes' => "**Likes** tea\nand coffee",
    ]], $this->bearer());
    $id = Customer::query()->value('id');

    $response->assertStatus(201)
        ->assertHeader('Location', url(customers((string) $id)))
        ->assertJsonPath('data.id', $id)
        ->assertJsonPath('data.name', 'Salma Nabil')
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('data.active', true)
        ->assertJsonPath('data.tags', ['vip', 'new'])
        ->assertJsonPath('data.balance', '12.50')
        ->assertJsonPath('data.birthday', '1999-03-04')
        ->assertJsonPath('data.opens_at', '09:30:00')
        ->assertJsonPath('data.last_visit_at', '2026-12-06T08:15:00Z')
        ->assertJsonPath('data.notes', "**Likes** tea\nand coffee");
    expect($response->headers->get('ETag'))->toBe('"'.$response->json('data._version').'"');

    $saved = Customer::query()->firstOrFail();
    expect($saved->team_id)->toBe(1)
        ->and($saved->getAttribute('secret_note'))->toBeNull();
});

it('never assigns what the resource does not allow', function (array $data, string $field, string $message) {
    $this->postJson(customers(), ['data' => ['name' => 'Eve'] + $data], $this->bearer())
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath("errors.{$field}.0", $message);

    expect(Customer::query()->count())->toBe(0);
})->with([
    'a hidden column' => [['secret_note' => 'x'], 'secret_note', 'This field does not exist.'],
    'an unpublished column' => [['team_id' => 9], 'team_id', 'This field does not exist.'],
    'the key' => [['id' => 50], 'id', 'This value is set by the server.'],
    'the version' => [['_version' => 'abc'], '_version', 'This value is set by the server.'],
    'a read-only field' => [['created_at' => '2020-01-01T00:00:00Z'], 'created_at', 'This field is read-only.'],
    'a computed field' => [['summary' => 'x'], 'summary', 'This field is read-only.'],
]);

it('validates every value for its kind', function (array $data, string $field) {
    $this->postJson(customers(), ['data' => $data + ['name' => 'Eve']], $this->bearer())
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => [$field]]);
})->with([
    'missing required' => [['name' => null], 'name'],
    'too long' => [['name' => str_repeat('a', 121)], 'name'],
    'email' => [['email' => 'not an email'], 'email'],
    'option' => [['status' => 'gone'], 'status'],
    'multi option' => [['tags' => ['vip', 'nope']], 'tags'],
    'multi not a list' => [['tags' => 'vip'], 'tags'],
    'decimal scale' => [['balance' => '1.234'], 'balance'],
    'decimal minimum' => [['balance' => '-1'], 'balance'],
    'date' => [['birthday' => '04/03/1999'], 'birthday'],
    'time' => [['opens_at' => '25:00'], 'opens_at'],
    'date time' => [['last_visit_at' => 'yesterday'], 'last_visit_at'],
    'boolean' => [['active' => 'maybe'], 'active'],
    'missing relation' => [['country_id' => 999999999], 'country_id'],
    'relation of wrong type' => [['country_id' => 'EG'], 'country_id'],
    'relation past 64 bits' => [['country_id' => '9223372036854775808'], 'country_id'],
    'relation as a boolean' => [['country_id' => true], 'country_id'],
    'relation as a list' => [['country_id' => [1]], 'country_id'],
    'a name that is not a field' => [['0' => 'x'], '_'],
]);

it('refuses duplicates of unique fields', function () {
    $token = $this->token();
    $this->postJson(customers(), ['data' => ['name' => 'A', 'email' => 'a@example.com']], $this->bearer($token))->assertStatus(201);

    $this->postJson(customers(), ['data' => ['name' => 'B', 'email' => 'a@example.com']], $this->bearer($token))
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['email']]);
});

it('updates only the given fields when the version matches', function () {
    $token = $this->token();
    $created = $this->postJson(customers(), ['data' => ['name' => 'Omar', 'phone' => '123']], $this->bearer($token))->json('data');

    $response = $this->patchJson(customers((string) $created['id']), ['data' => ['status' => 'blocked']], $this->bearer($token) + ['If-Match' => '"'.$created['_version'].'"']);

    $response->assertOk()
        ->assertJsonPath('data.status', 'blocked')
        ->assertJsonPath('data.phone', '123')
        ->assertJsonPath('data.name', 'Omar');
    expect($response->json('data._version'))->not->toBe($created['_version']);
});

it('refuses a change made on an old version and sends the current record', function () {
    $token = $this->token();
    $created = $this->postJson(customers(), ['data' => ['name' => 'Omar']], $this->bearer($token))->json('data');
    $this->patchJson(customers((string) $created['id']), ['data' => ['phone' => '555']], $this->bearer($token))->assertOk();

    $response = $this->patchJson(customers((string) $created['id']), ['data' => ['name' => 'Omar H.']], $this->bearer($token) + ['If-Match' => '"'.$created['_version'].'"']);

    $response->assertStatus(412)
        ->assertJsonPath('code', 'version_mismatch')
        ->assertJsonPath('current.phone', '555')
        ->assertJsonPath('current.name', 'Omar');
    expect($response->headers->get('ETag'))->toBe('"'.$response->json('current._version').'"')
        ->and(Customer::query()->value('name'))->toBe('Omar');
});

it('accepts weak and listed versions in If-Match', function () {
    $token = $this->token();
    $created = $this->postJson(customers(), ['data' => ['name' => 'Omar']], $this->bearer($token))->json('data');
    $id = (string) $created['id'];

    $this->patchJson(customers($id), ['data' => ['phone' => '1']], $this->bearer($token) + ['If-Match' => '"old", W/"'.$created['_version'].'"'])->assertOk();
    $this->patchJson(customers($id), ['data' => ['phone' => '2']], $this->bearer($token) + ['If-Match' => '*'])->assertOk();
});

it('can require If-Match for changes and deletions', function () {
    config(['tarandaly-data-api.require_if_match' => true]);
    $token = $this->token();
    $id = (string) $this->postJson(customers(), ['data' => ['name' => 'Omar']], $this->bearer($token))->assertStatus(201)->json('data.id');

    $this->patchJson(customers($id), ['data' => ['phone' => '1']], $this->bearer($token))
        ->assertStatus(428)
        ->assertJsonPath('code', 'precondition_required');
    $this->deleteJson(customers($id), [], $this->bearer($token))->assertStatus(428);
});

it('deletes a record at the version seen', function () {
    $token = $this->token();
    $created = $this->postJson(customers(), ['data' => ['name' => 'Omar']], $this->bearer($token))->json('data');
    $id = (string) $created['id'];

    $this->deleteJson(customers($id), [], $this->bearer($token) + ['If-Match' => '"stale"'])->assertStatus(412);
    $this->deleteJson(customers($id), [], $this->bearer($token) + ['If-Match' => '"'.$created['_version'].'"'])->assertNoContent();
    $this->deleteJson(customers($id), [], $this->bearer($token))->assertStatus(404);

    expect(Customer::query()->count())->toBe(0);
});

it('lets resources refuse a deletion with a reason', function () {
    $token = $this->token();
    $id = (string) $this->postJson(customers(), ['data' => ['name' => 'Omar', 'balance' => '5']], $this->bearer($token))->assertStatus(201)->json('data.id');

    $this->deleteJson(customers($id), [], $this->bearer($token))
        ->assertStatus(409)
        ->assertJsonPath('code', 'conflict')
        ->assertJsonPath('detail', 'A customer who still owes money cannot be deleted.');
});

it('turns database constraint errors into understandable problems', function () {
    $token = $this->token();
    $id = $this->postJson('/tarandaly/v1/tables/products/records', ['data' => ['name' => 'Tea']], $this->bearer($token))->json('data.id');
    DB::table('order_lines')->insert(['product_id' => $id, 'quantity' => 2]);

    $this->deleteJson('/tarandaly/v1/tables/products/records/'.$id, [], $this->bearer($token))
        ->assertStatus(409)
        ->assertJsonPath('code', 'conflict')
        ->assertJsonPath('detail', 'This record cannot be deleted because other records use it.');
    expect(Product::query()->count())->toBe(1);
});

it('keeps tokens to their abilities', function () {
    $reader = $this->token(['customers:read']);
    $writer = $this->token(['customers:read', 'customers:write']);
    $id = (string) Customer::query()->create(['name' => 'Omar'])->id;

    $this->postJson(customers(), ['data' => ['name' => 'X']], $this->bearer($reader))
        ->assertStatus(403)
        ->assertJsonPath('code', 'forbidden');
    $this->patchJson(customers($id), ['data' => ['name' => 'X']], $this->bearer($reader))->assertStatus(403);
    // write means create and update, not delete.
    $this->postJson(customers(), ['data' => ['name' => 'X']], $this->bearer($writer))->assertStatus(201);
    $this->patchJson(customers($id), ['data' => ['name' => 'Y']], $this->bearer($writer))->assertOk();
    $this->deleteJson(customers($id), [], $this->bearer($writer))->assertStatus(403);
    // Without read, the table cannot be reached at all.
    $this->postJson(customers(), ['data' => ['name' => 'X']], $this->bearer($this->token(['customers:write'])))->assertStatus(404);
});

it('keeps tables to the actions their resource allows', function () {
    $this->postJson('/tarandaly/v1/tables/countries/records', ['data' => ['name' => 'Jordan', 'code' => 'JO']], $this->bearer())
        ->assertStatus(403);
});

it('applies the policies of the user a token acts as', function () {
    $member = User::query()->create(['name' => 'Member', 'email' => 'm@example.com', 'team_id' => 1]);
    $admin = User::query()->create(['name' => 'Admin', 'email' => 'a@example.com', 'is_admin' => true]);
    $ours = (string) Customer::query()->create(['name' => 'Ours', 'team_id' => 1])->id;
    $theirs = (string) Customer::query()->create(['name' => 'Theirs', 'team_id' => 2])->id;
    $asMember = $this->token(user: (string) $member->id);

    $this->patchJson(customers($ours), ['data' => ['phone' => '1']], $this->bearer($asMember))->assertOk();
    $this->deleteJson(customers($ours), [], $this->bearer($asMember))->assertStatus(403);
    // A record the policy hides is not found, not forbidden.
    $this->getJson(customers($theirs), $this->bearer($asMember))->assertStatus(404);
    $list = $this->getJson(customers(), $this->bearer($asMember))->json('data');
    expect(collect($list)->pluck('name')->all())->toBe(['Ours']);

    $this->deleteJson(customers($ours), [], $this->bearer($this->token(user: (string) $admin->id)))->assertNoContent();
});

it('stops tokens whose user was deleted', function () {
    $user = User::query()->create(['name' => 'Gone', 'email' => 'g@example.com']);
    $token = $this->token(user: (string) $user->id);
    $user->delete();

    $this->getJson(customers(), $this->bearer($token))->assertStatus(401);
});

it('fills what the server owns for a tenant token', function () {
    $token = $this->token(tenant: '7');

    $this->postJson(customers(), ['data' => ['name' => 'Tenant customer']], $this->bearer($token))->assertStatus(201);

    expect(Customer::query()->value('team_id'))->toBe(7);
});

it('refuses relations to records the token cannot reach', function () {
    $token = $this->token(['customers:*']);

    $this->postJson(customers(), ['data' => ['name' => 'X', 'country_id' => Country::query()->value('id')]], $this->bearer($token))
        ->assertStatus(422)
        ->assertJsonPath('errors.country_id.0', 'This field is read-only.');
});

it('works with uuid keys', function () {
    $token = $this->token();
    $created = $this->postJson('/tarandaly/v1/tables/products/records', ['data' => ['name' => 'Tea', 'price' => 3]], $this->bearer($token));

    $created->assertStatus(201)->assertJsonPath('data.price', '3.00');
    $id = $created->json('data.id');
    expect($id)->toBe(Product::query()->value('id'))->and($id)->toMatch('/^[0-9a-f-]{36}$/');
    $this->getJson('/tarandaly/v1/tables/products/records/'.$id, $this->bearer($token))->assertOk();
    $this->getJson('/tarandaly/v1/tables/products/records/not-a-uuid', $this->bearer($token))->assertStatus(404);
});

it('refuses bodies that are not JSON objects', function (string $body, string $type) {
    $this->call('POST', customers(), [], [], [], $this->transformHeadersToServerVars($this->bearer() + ['Content-Type' => $type]), $body)
        ->assertStatus(400)
        ->assertJsonPath('code', 'invalid_request');
})->with([
    'broken JSON' => ['{"data": {', 'application/json'],
    'a list' => ['[1, 2]', 'application/json'],
    'no data member' => ['{"name": "x"}', 'application/json'],
    'a form' => ['name=x', 'application/x-www-form-urlencoded'],
]);

it('refuses bodies larger than the limit', function () {
    config(['tarandaly-data-api.max_request_kb' => 1]);

    $this->postJson(customers(), ['data' => ['name' => 'X', 'notes' => str_repeat('a', 2000)]], $this->bearer())
        ->assertStatus(413)
        ->assertJsonPath('code', 'payload_too_large');
});

it('keeps the exact text a client saves', function () {
    $this->postJson(customers(), ['data' => ['name' => '  spaced  ', 'phone' => '']], $this->bearer())
        ->assertStatus(201)
        ->assertJsonPath('data.name', '  spaced  ')
        ->assertJsonPath('data.phone', '');
});
