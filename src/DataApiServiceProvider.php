<?php

namespace Tarandaly\DataApi;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Tarandaly\DataApi\Auth\TokenManager;
use Tarandaly\DataApi\Changes\ChangeFeed;
use Tarandaly\DataApi\Changes\ChangeRecorder;
use Tarandaly\DataApi\Changes\ModelListener;
use Tarandaly\DataApi\Console\InstallCommand;
use Tarandaly\DataApi\Console\PruneCommand;
use Tarandaly\DataApi\Console\ResourceCommand;
use Tarandaly\DataApi\Console\RevokeTokenCommand;
use Tarandaly\DataApi\Console\TokenCommand;
use Tarandaly\DataApi\Console\TokensCommand;
use Tarandaly\DataApi\Http\Middleware\Authenticate;
use Tarandaly\DataApi\Http\Middleware\LimitRequestSize;
use Tarandaly\DataApi\Http\Middleware\PrepareResponse;
use Tarandaly\DataApi\Http\Middleware\RequireHttps;
use Tarandaly\DataApi\Http\Problem;
use Tarandaly\DataApi\Records\IdempotencyGuard;
use Tarandaly\DataApi\Records\Operations;
use Tarandaly\DataApi\Records\RecordService;
use Tarandaly\DataApi\Records\RecordValidator;
use Tarandaly\DataApi\Records\Serializer;
use Tarandaly\DataApi\Schema\SchemaBuilder;
use Throwable;

final class DataApiServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/tarandaly-data-api.php', 'tarandaly-data-api');

        foreach ([
            ChangeRecorder::class,
            DataApi::class,
            TokenManager::class,
            Serializer::class,
            RecordValidator::class,
            RecordService::class,
            IdempotencyGuard::class,
            Operations::class,
            ChangeFeed::class,
            SchemaBuilder::class,
            ModelListener::class,
        ] as $service) {
            $this->app->singleton($service);
        }
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/tarandaly-data-api.php' => config_path('tarandaly-data-api.php'),
        ], ['tarandaly-data-api', 'tarandaly-data-api-config']);
        $this->publishesMigrations([
            __DIR__.'/../database/migrations' => database_path('migrations'),
        ], ['tarandaly-data-api', 'tarandaly-data-api-migrations']);
        $this->publishes([
            __DIR__.'/../stubs/resource.stub' => base_path('stubs/tarandaly-resource.stub'),
        ], 'tarandaly-data-api-stubs');

        if (config('tarandaly-data-api.run_migrations', true)) {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                InstallCommand::class,
                TokenCommand::class,
                TokensCommand::class,
                RevokeTokenCommand::class,
                ResourceCommand::class,
                PruneCommand::class,
            ]);
        }

        if (! config('tarandaly-data-api.enabled', true)) {
            return;
        }

        $this->registerRoutes();
        $this->registerErrorRendering();
        /** @var Dispatcher $events */
        $events = $this->app->make('events');
        ModelListener::subscribe($events, (array) config('tarandaly-data-api.resources', []));
        $this->schedulePruning();
    }

    private function registerRoutes(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }
        $prefix = trim((string) config('tarandaly-data-api.prefix', 'tarandaly'), '/');
        $domain = config('tarandaly-data-api.domain');
        $attributes = [
            'prefix' => ($prefix === '' ? '' : $prefix.'/').'v1',
            'as' => 'tarandaly-data-api.',
            'middleware' => array_merge([
                PrepareResponse::class,
                RequireHttps::class,
                LimitRequestSize::class,
                Authenticate::class,
            ], array_values((array) config('tarandaly-data-api.middleware', []))),
        ];
        if (is_string($domain) && $domain !== '') {
            $attributes['domain'] = $domain;
        }
        Route::group($attributes, function (): void {
            require __DIR__.'/../routes/data-api.php';
        });
    }

    /**
     * Every error of an API request is answered as an RFC 9457 problem, without traces, also in
     * debug mode (the exception is still reported to the logs when it is a server error).
     */
    private function registerErrorRendering(): void
    {
        $this->callAfterResolving(ExceptionHandler::class, function (ExceptionHandler $handler): void {
            if (! method_exists($handler, 'renderable')) {
                return;
            }
            $handler->renderable(function (Throwable $e, Request $request) {
                if (! $this->app->make(DataApi::class)->handles($request)) {
                    return null;
                }

                return Problem::fromThrowable($e)->toResponse();
            });
        });
    }

    private function schedulePruning(): void
    {
        if (! config('tarandaly-data-api.changes.schedule_prune', true)) {
            return;
        }
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('tarandaly:prune')->dailyAt('03:17');
        });
    }
}
