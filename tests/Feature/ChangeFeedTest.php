<?php

use Illuminate\Support\Facades\DB;
use Tarandaly\DataApi\Changes\Change;
use Tarandaly\DataApi\Changes\ChangeRecorder;
use Tarandaly\DataApi\Facades\DataApi;
use Tarandaly\DataApi\Tests\Fixtures\Models\Country;
use Tarandaly\DataApi\Tests\Fixtures\Models\Customer;
use Tarandaly\DataApi\Tests\Fixtures\Models\Product;

function changes(string $query = ''): string
{
    return '/tarandaly/v1/changes'.($query === '' ? '' : '?'.$query);
}

it('starts with the current position and no changes', function () {
    Customer::query()->create(['name' => 'Before']);
    $position = (string) Change::query()->max('id');

    $response = $this->getJson(changes(), $this->bearer())->assertOk();

    $response->assertExactJson(['changes' => [], 'next_cursor' => $position, 'has_more' => false]);
    expect($response->headers->get('ETag'))->toBe('"'.$position.'"');
});

it('sends the changes after a position, as the records are now', function () {
    $token = $this->token();
    $start = $this->getJson(changes(), $this->bearer($token))->json('next_cursor');

    $mona = Customer::query()->create(['name' => 'Mona', 'balance' => '0']);
    $omar = Customer::query()->create(['name' => 'Omar']);
    $mona->update(['status' => 'blocked']);
    $omar->delete();

    $response = $this->getJson(changes('since='.$start), $this->bearer($token))->assertOk();

    $response->assertJsonPath('has_more', false)->assertJsonPath('next_cursor', (string) Change::query()->max('id'));
    $list = $response->json('changes');
    // Several changes of a record are collapsed into the latest, in the order of those.
    expect($list)->toHaveCount(2)
        ->and($list[0])->toMatchArray(['table' => 'customers', 'op' => 'upsert', 'id' => $mona->id])
        ->and($list[0]['data']['status'])->toBe('blocked')
        ->and($list[0]['version'])->toBe($list[0]['data']['_version'])
        ->and($list[0]['at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/')
        ->and($list[1])->toMatchArray(['table' => 'customers', 'op' => 'delete', 'id' => $omar->id])
        ->and($list[1])->not->toHaveKeys(['data', 'version']);
});

it('answers 304 when nothing changed since the position', function () {
    $token = $this->token();
    Customer::query()->create(['name' => 'A']);
    $position = $this->getJson(changes(), $this->bearer($token))->json('next_cursor');

    $this->get(changes('since='.$position), $this->bearer($token) + ['If-None-Match' => '"'.$position.'"'])
        ->assertStatus(304)
        ->assertHeader('ETag', '"'.$position.'"');

    Customer::query()->create(['name' => 'B']);
    $this->get(changes('since='.$position), $this->bearer($token) + ['If-None-Match' => '"'.$position.'"'])
        ->assertOk()
        ->assertJsonPath('changes.0.data.name', 'B');
});

it('pages through many changes', function () {
    $token = $this->token();
    foreach (range(1, 5) as $i) {
        Customer::query()->create(['name' => "C{$i}"]);
    }
    $customers = Customer::query()->orderBy('id')->pluck('id')->all();
    $second = (string) Change::query()->orderBy('id')->skip(1)->value('id');

    $first = $this->getJson(changes('since=0&limit=2'), $this->bearer($token))->assertOk();
    expect(collect($first->json('changes'))->pluck('id')->all())->toBe(array_slice($customers, 0, 2))
        ->and($first->json('has_more'))->toBeTrue()
        ->and($first->json('next_cursor'))->toBe($second);

    $rest = $this->getJson(changes('since='.$second.'&limit=10'), $this->bearer($token));
    expect(collect($rest->json('changes'))->pluck('id')->all())->toBe(array_slice($customers, 2))
        ->and($rest->json('has_more'))->toBeFalse();
});

it('can leave the records out', function () {
    Customer::query()->create(['name' => 'A']);

    $change = $this->getJson(changes('since=0&include=none'), $this->bearer())->json('changes.0');

    expect($change)->toHaveKeys(['table', 'op', 'id', 'version', 'at'])->not->toHaveKey('data');
});

it('sends only the asked tables, and only tables the token can read', function () {
    Country::query()->create(['name' => 'Egypt', 'code' => 'EG']);
    Customer::query()->create(['name' => 'A']);
    Product::query()->create(['name' => 'Tea']);

    $tables = fn ($response) => collect($response->json('changes'))->pluck('table')->all();
    expect($tables($this->getJson(changes('since=0&tables=countries,products'), $this->bearer())))->toBe(['countries', 'products'])
        ->and($tables($this->getJson(changes('since=0'), $this->bearer($this->token(['customers:read'])))))->toBe(['customers']);

    $this->getJson(changes('since=0&tables=countries'), $this->bearer($this->token(['customers:read'])))
        ->assertStatus(400)
        ->assertJsonPath('code', 'invalid_request');
});

it('uses string keys as they are', function () {
    $product = Product::query()->create(['name' => 'Tea']);

    $change = $this->getJson(changes('since=0'), $this->bearer())->json('changes.0');

    expect($change['id'])->toBe($product->id)->and($change['data']['name'])->toBe('Tea');
});

it('keeps other tenants out of a tenant token\'s feed', function () {
    $token = $this->token(tenant: '2');
    Customer::query()->create(['name' => 'Team one', 'team_id' => 1]);
    Customer::query()->create(['name' => 'Team two', 'team_id' => 2]);

    $list = $this->getJson(changes('since=0'), $this->bearer($token))->json('changes');

    expect($list)->toHaveCount(1)->and($list[0]['data']['name'])->toBe('Team two');
});

it('tells a tenant when a record leaves it', function () {
    $token = $this->token(tenant: '1');
    $customer = Customer::query()->create(['name' => 'Moving', 'team_id' => 1]);
    $position = $this->getJson(changes(), $this->bearer($token))->json('next_cursor');

    $customer->update(['team_id' => 2]);

    $list = $this->getJson(changes('since='.$position), $this->bearer($token))->json('changes');
    expect($list)->toHaveCount(1)->and($list[0])->toMatchArray(['op' => 'delete', 'id' => $customer->id]);

    // The new tenant receives it.
    $theirs = $this->getJson(changes('since='.$position), $this->bearer($this->token(tenant: '2')))->json('changes');
    expect($theirs[0])->toMatchArray(['op' => 'upsert', 'id' => $customer->id]);
});

it('sends a record that left the resource scope as a deletion', function () {
    $customer = Customer::query()->create(['name' => 'To archive']);
    $token = $this->token();
    $position = $this->getJson(changes(), $this->bearer($token))->json('next_cursor');

    $customer->update(['archived' => true]);

    expect($this->getJson(changes('since='.$position), $this->bearer($token))->json('changes.0.op'))->toBe('delete');
});

it('records changes only once their transaction commits', function () {
    try {
        DB::transaction(function () {
            Customer::query()->create(['name' => 'Rolled back']);
            throw new RuntimeException('stop');
        });
    } catch (RuntimeException) {
    }
    DB::transaction(fn () => Customer::query()->create(['name' => 'Kept']));

    $list = $this->getJson(changes('since=0'), $this->bearer())->json('changes');
    expect($list)->toHaveCount(1)->and($list[0]['data']['name'])->toBe('Kept');
});

it('never hands out a position past a recent gap', function () {
    config(['tarandaly-data-api.changes.gap_seconds' => 5]);
    $token = $this->token();
    Customer::query()->create(['name' => 'Settled']);
    $this->travel(6)->seconds();
    $a = Customer::query()->create(['name' => 'A']);
    Customer::query()->create(['name' => 'B']);
    $last = (int) Change::query()->max('id');
    // A change whose position was taken but is not committed yet ($last + 1), and a later one.
    Change::query()->insert(['id' => $last + 2, 'table_name' => 'customers', 'record_key' => (string) $a->id, 'op' => 'upsert', 'created_at' => ChangeRecorder::now()]);

    // Young changes are served while their positions follow each other.
    $page = $this->getJson(changes('since=0'), $this->bearer($token))->assertOk();
    expect($page->json('next_cursor'))->toBe((string) $last)
        ->and(collect($page->json('changes'))->pluck('data.name')->all())->toBe(['Settled', 'A', 'B']);

    // Once the gap is old enough, nothing can appear in it any more.
    $this->travel(6)->seconds();
    expect($this->getJson(changes('since='.$last), $this->bearer($token))->json('next_cursor'))->toBe((string) ($last + 2));
});

it('waits before serving a new feed whose first position is not 1', function () {
    config(['tarandaly-data-api.changes.gap_seconds' => 5]);
    $customer = Customer::query()->create(['name' => 'First']);
    Change::query()->delete();
    // Ids of rolled-back inserts are not reused: a new feed may start at any position.
    Change::query()->insert(['id' => 5, 'table_name' => 'customers', 'record_key' => (string) $customer->id, 'op' => 'upsert', 'created_at' => ChangeRecorder::now()]);
    $token = $this->token();

    expect($this->getJson(changes('since=0'), $this->bearer($token))->json('next_cursor'))->toBe('0');

    $this->travel(6)->seconds();
    $page = $this->getJson(changes('since=0'), $this->bearer($token))->assertOk();
    expect($page->json('next_cursor'))->toBe('5')
        ->and($page->json('changes.0.data.name'))->toBe('First');
});

it('expires cursors older than what the feed keeps', function () {
    $token = $this->token();
    Customer::query()->create(['name' => 'Old']);
    $this->travel(40)->days();
    Customer::query()->create(['name' => 'New']);
    $this->artisan('tarandaly:prune')->assertSuccessful();

    $this->getJson(changes('since=0'), $this->bearer($token))
        ->assertStatus(410)
        ->assertJsonPath('code', 'cursor_expired');
    $floor = Change::query()->where('op', Change::PRUNED)->value('id');
    $list = $this->getJson(changes('since='.$floor), $this->bearer($token))->assertOk()->json('changes');
    expect(collect($list)->pluck('data.name')->all())->toBe(['New']);
});

it('expires cursors from another state of the server', function () {
    $this->getJson(changes('since=999'), $this->bearer())->assertStatus(410);
    $this->getJson(changes('since=abc'), $this->bearer())->assertStatus(400)->assertJsonPath('code', 'invalid_cursor');
    $this->getJson(changes('include=all'), $this->bearer())->assertStatus(400);
});

it('records changes made outside Eloquent events when asked', function () {
    $customer = Customer::query()->create(['name' => 'A']);
    $position = $this->getJson(changes(), $this->bearer())->json('next_cursor');

    Customer::query()->whereKey($customer->id)->update(['name' => 'Mass update']);
    DataApi::recordChange($customer);
    DataApi::recordChange('customers', 99, 'delete');

    $list = $this->getJson(changes('since='.$position), $this->bearer())->json('changes');
    expect($list[0]['data']['name'])->toBe('Mass update')
        ->and($list[1])->toMatchArray(['op' => 'delete', 'id' => 99]);
});

it('can pause recording for imports', function () {
    DataApi::withoutRecording(function () {
        Customer::query()->create(['name' => 'Imported']);
    });

    expect(Change::query()->count())->toBe(0);
});

it('sends a changed key as a deletion of the old key', function () {
    $customer = Customer::query()->create(['name' => 'Renumbered']);
    $old = $customer->id;
    $position = $this->getJson(changes(), $this->bearer())->json('next_cursor');

    $customer->update(['id' => $old + 1000]);

    $list = $this->getJson(changes('since='.$position), $this->bearer())->json('changes');
    expect($list)->toHaveCount(2)
        ->and($list[0])->toMatchArray(['op' => 'delete', 'id' => $old])
        ->and($list[1])->toMatchArray(['op' => 'upsert', 'id' => $old + 1000]);
});
