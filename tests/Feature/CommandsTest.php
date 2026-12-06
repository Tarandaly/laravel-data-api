<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tarandaly\DataApi\Auth\Token;
use Tarandaly\DataApi\Auth\TokenManager;
use Tarandaly\DataApi\Changes\Change;
use Tarandaly\DataApi\Tests\Fixtures\Models\Customer;
use Tarandaly\DataApi\Tests\Fixtures\Models\User;

it('creates a token and shows it once', function () {
    $user = User::query()->create(['name' => 'Desk', 'email' => 'desk@example.com']);

    $exit = Artisan::call('tarandaly:token', [
        'name' => 'Front desk PC',
        '--ability' => ['customers:*', 'countries:read'],
        '--tenant' => '3',
        '--user' => (string) $user->id,
        '--expires' => '90',
    ]);
    $output = Artisan::output();

    expect($exit)->toBe(0);
    preg_match('/tdk_[A-Za-z0-9]{48}/', $output, $m);
    expect($m)->toHaveCount(1)
        ->and($output)->toContain('shown only once')->toContain('/tarandaly')
        ->and($output)->toContain('Connections (under the Data Manager) → Connect a database → Web app')
        ->toContain('Test connection')->toContain('Import a table…')
        ->not->toContain('Add data');

    $token = Token::query()->firstOrFail();
    expect($token->name)->toBe('Front desk PC')
        ->and($token->abilityList())->toBe(['customers:*', 'countries:read'])
        ->and($token->tenant)->toBe('3')
        ->and($token->user_id)->toBe((string) $user->id)
        ->and($token->expires_at?->isFuture())->toBeTrue()
        ->and(app(TokenManager::class)->find($m[0])?->id)->toBe($token->id);
});

it('refuses tokens without abilities or with bad ones', function () {
    $this->artisan('tarandaly:token', ['name' => 'X'])->assertFailed();
    $this->artisan('tarandaly:token', ['name' => 'X', '--ability' => ['customers:drop']])->assertFailed();
    $this->artisan('tarandaly:token', ['name' => 'X', '--ability' => ['*'], '--user' => '404'])->assertFailed();
    $this->artisan('tarandaly:token', ['name' => 'X', '--ability' => ['*'], '--expires' => 'soon'])->assertFailed();

    expect(Token::query()->count())->toBe(0);
});

it('warns about abilities for tables that are not published', function () {
    $this->artisan('tarandaly:token', ['name' => 'X', '--ability' => ['invoices:read']])
        ->expectsOutputToContain('No published table is named [invoices]')
        ->assertSuccessful();
});

it('lists and revokes tokens', function () {
    $this->token(['customers:read']);
    $plain = $this->token(['*']);
    $id = (string) app(TokenManager::class)->find($plain)?->id;

    $this->artisan('tarandaly:tokens')->expectsOutputToContain('customers:read')->assertSuccessful();
    $this->artisan('tarandaly:token-revoke', ['id' => [$id]])->expectsOutputToContain('1 token(s) revoked')->assertSuccessful();

    $this->getJson($this->api(), $this->bearer($plain))->assertStatus(401);
    $this->artisan('tarandaly:tokens', ['--all' => true])->expectsOutputToContain('revoked')->assertSuccessful();
});

it('prunes old changes and idempotency keys', function () {
    Customer::query()->create(['name' => 'A']);
    $this->postJson('/tarandaly/v1/tables/customers/records', ['data' => ['name' => 'B']], $this->bearer() + ['Idempotency-Key' => 'k']);
    $this->travel(31)->days();

    $this->artisan('tarandaly:prune')->expectsOutputToContain('expired idempotency key')->assertSuccessful();

    expect(Change::query()->pluck('op')->all())->toBe(['pruned'])
        ->and(DB::table('tarandaly_idempotency_keys')->count())->toBe(0);
});

it('writes a starting resource from the table of a model, leaving secrets out', function () {
    $path = app_path('Tarandaly/UserResource.php');
    File::delete($path);

    try {
        $this->artisan('tarandaly:resource', ['model' => User::class])
            ->expectsOutputToContain('Left out (hidden or secret-looking): password')
            ->assertSuccessful();

        $code = File::get($path);
        expect($code)->toContain('final class UserResource extends Resource')
            ->toContain("protected static ?string \$title = 'name';")
            ->toContain("Field::text('name')")
            ->toContain('->required()')
            ->toContain("Field::email('email')")
            ->toContain("Field::boolean('is_admin')")
            ->toContain("Field::integer('team_id')->filterable(), // A relation?")
            ->toContain("Field::dateTime('created_at')->readOnly()->role('created_at')")
            ->not->toContain("'password'")
            ->not->toContain("Field::integer('id')");

        // The generated class is valid PHP.
        $check = new Process([PHP_BINARY, '-l', $path]);
        $check->run();
        expect($check->isSuccessful())->toBeTrue();

        $this->artisan('tarandaly:resource', ['model' => User::class])->assertFailed();
    } finally {
        File::delete($path);
    }
});

it('explains how to install', function () {
    // The whole list is one write: before Laravel 13.x, expectsOutputToContain() matches one
    // expected text per write, so the output is read whole instead.
    expect(Artisan::call('tarandaly:install'))->toBe(0)
        ->and(Artisan::output())->toContain('tarandaly:token')
        ->toContain('Connections → Connect a database → Web app')
        ->toContain('Import a table…')
        ->not->toContain('Add data');
    File::delete(config_path('tarandaly-data-api.php'));
});
