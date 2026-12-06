<?php

use Tarandaly\DataApi\Tests\Fixtures\Models\Customer;

function batch(): string
{
    return '/tarandaly/v1/batch';
}

it('creates a record once per idempotency key', function () {
    $token = $this->token();
    $headers = $this->bearer($token) + ['Idempotency-Key' => 'key-1'];

    $first = $this->postJson('/tarandaly/v1/tables/customers/records', ['data' => ['name' => 'Salma']], $headers)->assertStatus(201);
    $again = $this->postJson('/tarandaly/v1/tables/customers/records', ['data' => ['name' => 'Salma']], $headers);

    $again->assertStatus(201)
        ->assertHeader('Idempotent-Replayed', 'true')
        ->assertHeader('Location', $first->headers->get('Location'))
        ->assertJsonPath('data', $first->json('data'));
    expect(Customer::query()->count())->toBe(1);
});

it('refuses an idempotency key reused for another request', function () {
    $headers = $this->bearer() + ['Idempotency-Key' => 'key-2'];
    $this->postJson('/tarandaly/v1/tables/customers/records', ['data' => ['name' => 'A']], $headers)->assertStatus(201);

    $this->postJson('/tarandaly/v1/tables/customers/records', ['data' => ['name' => 'B']], $headers)
        ->assertStatus(422)
        ->assertJsonPath('code', 'idempotency_key_reused');
    expect(Customer::query()->count())->toBe(1);
});

it('matches idempotent requests whatever the order of their values', function () {
    $headers = $this->bearer() + ['Idempotency-Key' => 'key-3'];
    $this->postJson('/tarandaly/v1/tables/customers/records', ['data' => ['name' => 'A', 'phone' => '1']], $headers)->assertStatus(201);

    $this->postJson('/tarandaly/v1/tables/customers/records', ['data' => ['phone' => '1', 'name' => 'A']], $headers)
        ->assertStatus(201)
        ->assertHeader('Idempotent-Replayed', 'true');
});

it('keeps idempotency keys per token and forgets failed attempts', function () {
    $this->postJson('/tarandaly/v1/tables/customers/records', ['data' => ['name' => 'A']], $this->bearer() + ['Idempotency-Key' => 'shared'])->assertStatus(201);
    $this->postJson('/tarandaly/v1/tables/customers/records', ['data' => ['name' => 'A']], $this->bearer() + ['Idempotency-Key' => 'shared'])
        ->assertStatus(201)
        ->assertHeaderMissing('Idempotent-Replayed');

    $token = $this->token();
    $this->postJson('/tarandaly/v1/tables/customers/records', ['data' => ['name' => null]], $this->bearer($token) + ['Idempotency-Key' => 'retry'])->assertStatus(422);
    $this->postJson('/tarandaly/v1/tables/customers/records', ['data' => ['name' => null]], $this->bearer($token) + ['Idempotency-Key' => 'retry'])->assertStatus(422);
    expect(Customer::query()->count())->toBe(2);
});

it('refuses malformed idempotency keys', function () {
    $this->postJson('/tarandaly/v1/tables/customers/records', ['data' => ['name' => 'A']], $this->bearer() + ['Idempotency-Key' => str_repeat('k', 129)])
        ->assertStatus(400);
});

it('expires idempotency keys after their time', function () {
    $headers = $this->bearer() + ['Idempotency-Key' => 'old'];
    $this->postJson('/tarandaly/v1/tables/customers/records', ['data' => ['name' => 'A']], $headers)->assertStatus(201);

    $this->travel(25)->hours();

    $this->postJson('/tarandaly/v1/tables/customers/records', ['data' => ['name' => 'A']], $headers)
        ->assertStatus(201)
        ->assertHeaderMissing('Idempotent-Replayed');
    expect(Customer::query()->count())->toBe(2);
});

it('runs the operations of a batch one by one', function () {
    $token = $this->token();
    $omar = $this->postJson('/tarandaly/v1/tables/customers/records', ['data' => ['name' => 'Omar']], $this->bearer($token))->json('data');
    $toDelete = Customer::query()->create(['name' => 'To delete']);

    $response = $this->postJson(batch(), ['operations' => [
        ['op' => 'create', 'table' => 'customers', 'ref' => 'new-1', 'data' => ['name' => 'Salma']],
        ['op' => 'update', 'table' => 'customers', 'id' => $omar['id'], 'version' => $omar['_version'], 'data' => ['status' => 'blocked']],
        ['op' => 'create', 'table' => 'customers', 'ref' => 'bad', 'data' => ['name' => null]],
        ['op' => 'delete', 'table' => 'customers', 'id' => (string) $toDelete->id],
        ['op' => 'update', 'table' => 'customers', 'id' => $omar['id'], 'version' => $omar['_version'], 'data' => ['status' => 'active']],
        ['op' => 'create', 'table' => 'countries', 'data' => ['name' => 'Jordan', 'code' => 'JO']],
    ]], $this->bearer($token));

    $response->assertOk()
        ->assertJsonPath('committed', true)
        ->assertJsonPath('results.0.ref', 'new-1')
        ->assertJsonPath('results.0.status', 201)
        ->assertJsonPath('results.0.data.name', 'Salma')
        ->assertJsonPath('results.1.status', 200)
        ->assertJsonPath('results.1.data.status', 'blocked')
        ->assertJsonPath('results.2.ref', 'bad')
        ->assertJsonPath('results.2.status', 422)
        ->assertJsonPath('results.2.problem.code', 'validation_failed')
        ->assertJsonPath('results.3.status', 204)
        ->assertJsonPath('results.4.status', 412)
        ->assertJsonPath('results.4.problem.code', 'version_mismatch')
        ->assertJsonPath('results.5.status', 403);
    // Ordered: PostgreSQL returns an updated row after the others.
    expect(Customer::query()->orderBy('id')->pluck('name')->all())->toBe(['Omar', 'Salma']);
});

it('keeps all or nothing of an atomic batch', function () {
    $token = $this->token();

    $ok = $this->postJson(batch(), ['atomic' => true, 'operations' => [
        ['op' => 'create', 'table' => 'customers', 'data' => ['name' => 'A']],
        ['op' => 'create', 'table' => 'customers', 'data' => ['name' => 'B']],
    ]], $this->bearer($token));
    $ok->assertOk()->assertJsonPath('committed', true)->assertJsonCount(2, 'results');
    [$a, $b] = [$ok->json('results.0.data.id'), $ok->json('results.1.data.id')];

    $failed = $this->postJson(batch(), ['atomic' => true, 'operations' => [
        ['op' => 'create', 'table' => 'customers', 'ref' => 'c', 'data' => ['name' => 'C']],
        ['op' => 'update', 'table' => 'customers', 'id' => $a, 'data' => ['name' => 'A2']],
        ['op' => 'create', 'table' => 'customers', 'ref' => 'd', 'data' => ['email' => 'no-name@example.com']],
        ['op' => 'delete', 'table' => 'customers', 'id' => $b],
    ]], $this->bearer($token));

    $failed->assertOk()
        ->assertJsonPath('committed', false)
        ->assertJsonPath('results.0.ref', 'c')
        ->assertJsonPath('results.0.status', 424)
        ->assertJsonPath('results.0.problem.code', 'failed_dependency')
        ->assertJsonPath('results.1.status', 424)
        ->assertJsonPath('results.2.ref', 'd')
        ->assertJsonPath('results.2.status', 422)
        ->assertJsonPath('results.3.status', 424);
    expect(Customer::query()->orderBy('id')->pluck('name')->all())->toBe(['A', 'B']);
});

it('replays idempotent creations inside batches', function () {
    $token = $this->token();
    $operations = ['operations' => [['op' => 'create', 'table' => 'customers', 'idempotency_key' => 'b-1', 'data' => ['name' => 'Once']]]];

    $first = $this->postJson(batch(), $operations, $this->bearer($token))->json('results.0');
    $second = $this->postJson(batch(), $operations, $this->bearer($token))->json('results.0');

    expect($second)->toBe($first)->and(Customer::query()->count())->toBe(1);
});

it('refuses malformed batches as a whole', function (array $body, int $status) {
    $this->postJson(batch(), $body, $this->bearer())->assertStatus($status);
    expect(Customer::query()->count())->toBe(0);
})->with([
    'no operations' => [['operations' => []], 400],
    'operations not a list' => [['operations' => ['a' => 1]], 400],
    'unknown op' => [['operations' => [['op' => 'upsert', 'table' => 'customers', 'data' => []]]], 400],
    'bad table name' => [['operations' => [['op' => 'create', 'table' => 'Customers;', 'data' => []]]], 400],
    'update without id' => [['operations' => [['op' => 'update', 'table' => 'customers', 'data' => []]]], 400],
    'create without data' => [['operations' => [['op' => 'create', 'table' => 'customers']]], 400],
    'atomic not boolean' => [['atomic' => 'yes', 'operations' => [['op' => 'delete', 'table' => 'customers', 'id' => 1]]], 400],
    'a valid op after an invalid one' => [['operations' => [['op' => 'create', 'table' => 'customers', 'data' => ['name' => 'A']], ['op' => 'nope']]], 400],
]);

it('limits the number of operations', function () {
    config(['tarandaly-data-api.batch.max_operations' => 2]);
    $op = ['op' => 'create', 'table' => 'customers', 'data' => ['name' => 'A']];

    $this->postJson(batch(), ['operations' => [$op, $op, $op]], $this->bearer())
        ->assertStatus(413)
        ->assertJsonPath('code', 'payload_too_large');
});

it('is not found when batches are turned off', function () {
    config(['tarandaly-data-api.batch.max_operations' => null]);

    $this->postJson(batch(), ['operations' => [['op' => 'delete', 'table' => 'customers', 'id' => 1]]], $this->bearer())
        ->assertStatus(404);
});
