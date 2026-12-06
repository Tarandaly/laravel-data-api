<?php

namespace Tarandaly\DataApi\Changes;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Tarandaly\DataApi\DataApi;
use Tarandaly\DataApi\Resource;
use Throwable;

/**
 * Listens to the Eloquent events of the published models and records them in the change feed.
 */
final class ModelListener
{
    public const EVENTS = ['created', 'updated', 'deleted', 'restored', 'forceDeleted'];

    public function __construct(
        private readonly DataApi $api,
        private readonly ChangeRecorder $recorder,
    ) {}

    /**
     * Subscribes to the events of the models of the configured resources. Only the class names are
     * read here: nothing is resolved before a model actually changes.
     *
     * @param  array<array-key, mixed>  $resources  resource classes
     */
    public static function subscribe(Dispatcher $events, array $resources): void
    {
        foreach ($resources as $class) {
            if (! is_string($class) || ! is_subclass_of($class, Resource::class)) {
                continue;
            }
            try {
                $model = $class::model();
            } catch (Throwable) {
                // An incomplete resource: the API reports it clearly when it is first used.
                continue;
            }
            foreach (self::EVENTS as $event) {
                $events->listen("eloquent.{$event}: {$model}", function (Model $record) use ($event): void {
                    app(self::class)->handle($record, $event);
                });
            }
        }
    }

    public function handle(Model $record, string $event): void
    {
        $resource = $this->api->resourceForModel($record);
        if ($resource !== null) {
            $this->recorder->modelEvent($resource, $record, $event);
        }
    }
}
