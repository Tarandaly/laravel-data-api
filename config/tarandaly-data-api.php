<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Enabled
    |--------------------------------------------------------------------------
    |
    | Turns the routes of the Tarandaly Data API on or off.
    |
    */

    'enabled' => env('TARANDALY_DATA_API_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Address
    |--------------------------------------------------------------------------
    |
    | The API answers under https://your-app/{prefix}/v1. Users paste
    | https://your-app/{prefix} into Tarandaly. A domain limits the routes to
    | one host (for example "api.example.com").
    |
    */

    'prefix' => env('TARANDALY_DATA_API_PREFIX', 'tarandaly'),

    'domain' => env('TARANDALY_DATA_API_DOMAIN'),

    /*
    |--------------------------------------------------------------------------
    | Name
    |--------------------------------------------------------------------------
    |
    | The name of the application, shown to users after a connection test.
    |
    */

    'name' => env('TARANDALY_DATA_API_NAME', env('APP_NAME', 'Laravel')),

    /*
    |--------------------------------------------------------------------------
    | Resources
    |--------------------------------------------------------------------------
    |
    | The models you publish, one Resource class each (see
    | `php artisan tarandaly:resource`). Nothing else is reachable.
    |
    */

    'resources' => [
        // App\Tarandaly\CustomerResource::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTPS
    |--------------------------------------------------------------------------
    |
    | Requests over plain HTTP are refused, except from the computer itself
    | (localhost). Behind a proxy that ends TLS, configure Laravel's trusted
    | proxies so the request is seen as secure. Turn this off only on a
    | private network you trust.
    |
    */

    'require_https' => env('TARANDALY_DATA_API_REQUIRE_HTTPS', true),

    /*
    |--------------------------------------------------------------------------
    | Middleware
    |--------------------------------------------------------------------------
    |
    | Extra middleware run after the token is checked (tenancy, logging...).
    |
    */

    'middleware' => [],

    /*
    |--------------------------------------------------------------------------
    | Policies
    |--------------------------------------------------------------------------
    |
    | When a token acts as a user (`--user`), the Laravel policies of the
    | models are checked for that user (viewAny, view, create, update,
    | delete), on top of the token's abilities.
    |
    */

    'policies' => true,

    /*
    |--------------------------------------------------------------------------
    | Users
    |--------------------------------------------------------------------------
    |
    | The model of the users tokens may act as. Null uses the model of the
    | default authentication provider.
    |
    */

    'user_model' => null,

    /*
    |--------------------------------------------------------------------------
    | Limits
    |--------------------------------------------------------------------------
    */

    'rate_limit' => [
        // Requests per minute and token.
        'per_minute' => (int) env('TARANDALY_DATA_API_RATE_LIMIT', 120),
        // Requests per minute and address with a missing or wrong token.
        'unauthenticated_per_minute' => 30,
    ],

    'pagination' => [
        'default' => 100,
        'max' => 500,
    ],

    'batch' => [
        // Null turns /batch off.
        'max_operations' => 100,
    ],

    // Largest request body, in kilobytes.
    'max_request_kb' => 1024,

    // Compress answers larger than 1 KB with gzip when the client accepts it
    // (skipped when PHP or the web server already compresses them).
    'compress' => true,

    // Updates and deletions must send If-Match (428 otherwise).
    'require_if_match' => false,

    'changes' => [
        // Changes older than this are removed by `tarandaly:prune`.
        'retention_days' => 30,
        'max_limit' => 1000,
        // A change is only served once no change with a smaller position can
        // still be committed: at most this many seconds after it was made.
        // 0 serves every change at once; use it only where changes are written
        // one at a time (SQLite), or in tests.
        'gap_seconds' => 5,
        // Run `tarandaly:prune` every day with the scheduler.
        'schedule_prune' => true,
    ],

    'idempotency' => [
        // How long the answer of a creation is kept for its Idempotency-Key.
        'ttl_hours' => 24,
    ],

    /*
    |--------------------------------------------------------------------------
    | Database
    |--------------------------------------------------------------------------
    |
    | The tables of the package (tokens, changes, idempotency keys). Set
    | `run_migrations` to false after publishing the migrations to edit them.
    |
    */

    'connection' => null,

    'run_migrations' => true,

    'tables' => [
        'tokens' => 'tarandaly_tokens',
        'changes' => 'tarandaly_changes',
        'idempotency' => 'tarandaly_idempotency_keys',
    ],

];
