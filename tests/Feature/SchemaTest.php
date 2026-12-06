<?php

it('lists the published tables with their fields', function () {
    $response = $this->getJson($this->api('schema'), $this->bearer());

    $response->assertOk()->assertHeader('ETag');
    $tables = collect($response->json('tables'))->keyBy('name');
    expect($tables->keys()->all())->toBe(['countries', 'customers', 'products']);

    $customers = $tables['customers'];
    expect($customers['label'])->toBe('Customers')
        ->and($customers['description'])->toBe('People who buy from the shop.')
        ->and($customers['key'])->toBe(['name' => 'id', 'type' => 'integer'])
        ->and($customers['title'])->toBe('name')
        ->and($customers['search'])->toBeTrue()
        ->and($customers['abilities'])->toBe(['read' => true, 'create' => true, 'update' => true, 'delete' => true]);

    $fields = collect($customers['fields'])->keyBy('name');
    // Only the listed fields: never the key twice, hidden or unlisted columns.
    expect($fields->keys()->all())->toBe([
        'name', 'email', 'phone', 'status', 'tags', 'balance', 'birthday', 'opens_at', 'last_visit_at',
        'notes', 'active', 'country_id', 'summary', 'created_at', 'updated_at',
    ]);
    expect($fields['name'])->toMatchArray([
        'label' => 'Name', 'kind' => 'text', 'required' => true, 'nullable' => false, 'read_only' => false,
        'max_length' => 120, 'sortable' => true, 'searchable' => true,
    ])
        ->and($fields['status']['options'][0])->toBe(['value' => 'active', 'label' => 'Active', 'color' => 'green'])
        ->and($fields['status']['default'])->toBe('active')
        ->and($fields['balance'])->toMatchArray(['kind' => 'decimal', 'scale' => 2, 'min' => 0])
        ->and($fields['notes']['format'])->toBe('markdown')
        ->and($fields['country_id'])->toMatchArray(['kind' => 'relation', 'relation' => ['table' => 'countries', 'type' => 'belongs_to'], 'label' => 'Country'])
        ->and($fields['summary'])->toMatchArray(['read_only' => true, 'sortable' => false, 'filterable' => []])
        ->and($fields['created_at'])->toMatchArray(['role' => 'created_at', 'read_only' => true])
        ->and($fields['email']['unique'])->toBeTrue();

    expect($tables['products']['key'])->toBe(['name' => 'id', 'type' => 'uuid'])
        ->and($tables['countries']['abilities'])->toBe(['read' => true, 'create' => false, 'update' => false, 'delete' => false]);
});

it('shows a token only the tables it can read, with its abilities', function () {
    $token = $this->token(['customers:read', 'customers:update']);

    $tables = collect($this->getJson($this->api('schema'), $this->bearer($token))->assertOk()->json('tables'))->keyBy('name');

    expect($tables->keys()->all())->toBe(['customers'])
        ->and($tables['customers']['abilities'])->toBe(['read' => true, 'create' => false, 'update' => true, 'delete' => false]);

    // The relation points to a table the token cannot read: the key only, read-only, unnamed.
    $country = collect($tables['customers']['fields'])->firstWhere('name', 'country_id');
    expect($country['kind'])->toBe('integer')
        ->and($country['read_only'])->toBeTrue()
        ->and($country)->not->toHaveKey('relation');
});

it('answers 304 when the schema did not change', function () {
    $token = $this->token();
    $etag = $this->getJson($this->api('schema'), $this->bearer($token))->headers->get('ETag');

    $this->get($this->api('schema'), $this->bearer($token) + ['If-None-Match' => $etag])
        ->assertStatus(304)
        ->assertHeader('ETag', $etag)
        ->assertContent('');
    $this->get($this->api('schema'), $this->bearer($token) + ['If-None-Match' => '"other"'])->assertOk();
});

it('gives each token the schema version of what it sees', function () {
    $all = $this->getJson($this->api('schema'), $this->bearer())->json('version');
    $some = $this->getJson($this->api('schema'), $this->bearer($this->token(['customers:read'])))->json('version');

    expect($all)->not->toBe($some);
});
