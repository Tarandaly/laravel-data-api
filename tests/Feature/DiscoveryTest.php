<?php

use Tarandaly\DataApi\Auth\Token;

it('describes the server, the token and the capabilities', function () {
    $token = $this->token(['customers:*', 'countries:read'], expires: now()->addDays(30));

    $this->getJson($this->api(), $this->bearer($token))
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertJsonPath('protocol', 'tarandaly-data-api')
        ->assertJsonPath('version', '1.0')
        ->assertJsonPath('server.name', 'Test Shop')
        ->assertJsonPath('server.software', 'tarandaly/laravel-data-api')
        ->assertJsonPath('token.name', 'Test device')
        ->assertJsonPath('token.abilities', ['customers:*', 'countries:read'])
        ->assertJsonPath('capabilities.records.max_limit', 500)
        ->assertJsonPath('capabilities.records.default_limit', 100)
        ->assertJsonPath('capabilities.records.idempotency', true)
        ->assertJsonPath('capabilities.batch.max_operations', 100)
        ->assertJsonPath('capabilities.batch.atomic', true)
        ->assertJsonPath('capabilities.changes.retention_days', 30)
        ->assertJsonPath('limits.max_request_bytes', 1048576)
        ->assertJsonPath('limits.rate_limit.requests', 1000)
        ->assertJsonPath('limits.rate_limit.per_seconds', 60);
});

it('announces no batch when batches are turned off', function () {
    config(['tarandaly-data-api.batch.max_operations' => null]);

    $this->getJson($this->api(), $this->bearer())->assertOk()->assertJsonPath('capabilities.batch', null);
});

it('refuses requests without a valid token as problems', function (?string $header) {
    $headers = $header === null ? [] : ['Authorization' => $header];

    $this->getJson($this->api(), $headers)
        ->assertStatus(401)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader('WWW-Authenticate', 'Bearer realm="tarandaly", error="invalid_token"')
        ->assertJsonPath('code', 'unauthenticated')
        ->assertJsonPath('status', 401);
})->with([
    'no header' => null,
    'not bearer' => 'Basic dXNlcjpwYXNz',
    'unknown token' => 'Bearer tdk_'.str_repeat('a', 48),
    'wrong prefix' => 'Bearer abc',
]);

it('refuses revoked and expired tokens', function () {
    $revoked = $this->token();
    Token::query()->update(['revoked_at' => now()]);
    $this->getJson($this->api(), $this->bearer($revoked))->assertStatus(401);

    $expired = $this->token(expires: now()->subMinute());
    $this->getJson($this->api(), $this->bearer($expired))->assertStatus(401);
});

it('stores only a hash of each token', function () {
    $plain = $this->token();

    $row = Token::query()->firstOrFail();
    expect($plain)->toStartWith('tdk_')->toHaveLength(52)
        ->and($row->token_hash)->toBe(hash('sha256', $plain))
        ->and(json_encode($row->getAttributes()))->not->toContain($plain);
});

it('remembers when a token was last used', function () {
    $token = $this->token();
    expect(Token::query()->value('last_used_at'))->toBeNull();

    $this->getJson($this->api(), $this->bearer($token))->assertOk();

    expect(Token::query()->value('last_used_at'))->not->toBeNull();
});

it('requires https except on the computer itself', function () {
    $token = $this->token();

    $this->getJson('http://shop.example.com'.$this->api(), $this->bearer($token))
        ->assertStatus(403)
        ->assertJsonPath('code', 'https_required');
    $this->getJson('https://shop.example.com'.$this->api(), $this->bearer($token))->assertOk();
    $this->getJson('http://localhost'.$this->api(), $this->bearer($token))->assertOk();
    $this->getJson('http://127.0.0.1'.$this->api(), $this->bearer($token))->assertOk();

    // A loopback host name from another address is not the computer itself.
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
        ->getJson('http://localhost'.$this->api(), $this->bearer($token))
        ->assertStatus(403);
});

it('can allow plain http on a private network when told to', function () {
    config(['tarandaly-data-api.require_https' => false]);

    $this->getJson('http://192.168.1.20'.$this->api(), $this->bearer())->assertOk();
});

it('answers unknown paths and methods with problems', function () {
    $token = $this->token();

    $this->getJson($this->api('nothing/here'), $this->bearer($token))
        ->assertStatus(404)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'not_found');
    $this->putJson($this->api('tables/customers/records'), [], $this->bearer($token))
        ->assertStatus(405)
        ->assertJsonPath('code', 'method_not_allowed');
});

it('limits the rate of requests per token', function () {
    config(['tarandaly-data-api.rate_limit.per_minute' => 2]);
    $token = $this->token();

    $this->getJson($this->api(), $this->bearer($token))->assertOk()->assertHeader('X-RateLimit-Remaining', '1');
    $this->getJson($this->api(), $this->bearer($token))->assertOk()->assertHeader('X-RateLimit-Remaining', '0');
    $this->getJson($this->api(), $this->bearer($token))
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertJsonPath('code', 'rate_limited');

    // Another token has its own budget.
    $this->getJson($this->api(), $this->bearer($this->token()))->assertOk();
});

it('limits the rate of requests without a valid token per address', function () {
    config(['tarandaly-data-api.rate_limit.unauthenticated_per_minute' => 2]);
    $wrong = ['Authorization' => 'Bearer tdk_'.str_repeat('x', 48)];

    $this->getJson($this->api(), $wrong)->assertStatus(401);
    $this->getJson($this->api(), $wrong)->assertStatus(401);
    $this->getJson($this->api(), $wrong)->assertStatus(429)->assertHeader('Retry-After');
});

it('compresses large answers when the client accepts gzip', function () {
    $token = $this->token();
    $response = $this->get($this->api('schema'), $this->bearer($token) + ['Accept-Encoding' => 'gzip']);

    $response->assertOk()->assertHeader('Content-Encoding', 'gzip');
    $schema = json_decode(gzdecode($response->getContent()), true);
    expect($schema['tables'])->not->toBeEmpty();

    $this->get($this->api('schema'), $this->bearer($token) + ['Accept-Encoding' => 'gzip;q=0'])
        ->assertOk()
        ->assertHeaderMissing('Content-Encoding');
});

it('does not reveal internal errors, even in debug mode', function () {
    config(['app.debug' => true]);

    $response = $this->postJson($this->api('tables/products/records'), ['data' => ['name' => 'explode']], $this->bearer());

    $response->assertStatus(500)->assertJsonPath('code', 'server_error');
    expect($response->getContent())->not->toContain('Boom')->not->toContain('trace')->not->toContain('.php');
});
