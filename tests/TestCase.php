<?php

namespace Tarandaly\DataApi\Tests;

use DateTimeInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Orchestra\Testbench\TestCase as Orchestra;
use Tarandaly\DataApi\Auth\TokenManager;
use Tarandaly\DataApi\DataApiServiceProvider;
use Tarandaly\DataApi\Tests\Fixtures\Models\Customer;
use Tarandaly\DataApi\Tests\Fixtures\Models\CustomerPolicy;
use Tarandaly\DataApi\Tests\Fixtures\Models\User;
use Tarandaly\DataApi\Tests\Fixtures\Resources\CountryResource;
use Tarandaly\DataApi\Tests\Fixtures\Resources\CustomerResource;
use Tarandaly\DataApi\Tests\Fixtures\Resources\ProductResource;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [DataApiServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        // CI runs the suite on MySQL and PostgreSQL too (DB_CONNECTION=mysql|pgsql).
        $connection = (string) (getenv('DB_CONNECTION') ?: 'testing');
        $app['config']->set('database.default', $connection);
        $app['config']->set('database.connections.testing.foreign_key_constraints', true);
        $app['config']->set('app.timezone', 'UTC');
        $app['config']->set('auth.providers.users.model', User::class);
        $app['config']->set('tarandaly-data-api.name', 'Test Shop');
        $app['config']->set('tarandaly-data-api.resources', [
            CountryResource::class,
            CustomerResource::class,
            ProductResource::class,
        ]);
        $app['config']->set('tarandaly-data-api.rate_limit.per_minute', 1000);
        $app['config']->set('tarandaly-data-api.rate_limit.unauthenticated_per_minute', 1000);
        // Ids taken by rolled-back test transactions are not reused on MySQL and PostgreSQL, and
        // the tests write one change at a time: serve changes at once. The wait has its own tests.
        $app['config']->set('tarandaly-data-api.changes.gap_seconds', 0);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Fixtures/migrations');
    }

    protected function setUp(): void
    {
        parent::setUp();
        Gate::policy(Customer::class, CustomerPolicy::class);
    }

    /**
     * Creates a token and returns its secret.
     *
     * @param  list<string>  $abilities
     */
    protected function token(array $abilities = ['*'], ?string $tenant = null, ?string $user = null, ?DateTimeInterface $expires = null): string
    {
        return app(TokenManager::class)->create('Test device', $abilities, $tenant, $user, $expires)['plain'];
    }

    /**
     * Headers of an API request with a token.
     *
     * @return array<string, string>
     */
    protected function bearer(?string $token = null): array
    {
        return ['Authorization' => 'Bearer '.($token ?? $this->token())];
    }

    /** The URL of an API path. */
    protected function api(string $path = ''): string
    {
        return '/tarandaly/v1'.($path === '' ? '' : '/'.ltrim($path, '/'));
    }
}
