<?php

namespace Tarandaly\DataApi;

use Composer\InstalledVersions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Tarandaly\DataApi\Changes\ChangeRecorder;
use Throwable;

/**
 * The published resources, by table name, checked once when first used.
 */
class DataApi
{
    public const PROTOCOL = 'tarandaly-data-api';

    public const PROTOCOL_VERSION = '1.0';

    public const PACKAGE = 'tarandaly/laravel-data-api';

    private const TABLE_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

    /** @var array<string, Resource>|null */
    private ?array $resources = null;

    public function __construct(private readonly ChangeRecorder $recorder) {}

    /** @return array<string, Resource> */
    public function resources(): array
    {
        return $this->resources ??= $this->load();
    }

    public function resource(string $table): ?Resource
    {
        return $this->resources()[$table] ?? null;
    }

    /** The resource publishing a model class, if any. */
    public function resourceForModel(Model|string $model): ?Resource
    {
        $class = is_string($model) ? $model : $model::class;
        foreach ($this->resources() as $resource) {
            if (is_a($class, $resource::model(), true)) {
                return $resource;
            }
        }

        return null;
    }

    /**
     * What the context may do with a table: the resource's actions, the token's abilities and
     * the resource's authorization (policies) for the table as a whole.
     *
     * @return array{read: bool, create: bool, update: bool, delete: bool}
     */
    public function abilities(Resource $resource, Context $context): array
    {
        $out = [];
        foreach (['read', 'create', 'update', 'delete'] as $action) {
            $out[$action] = in_array($action, $resource::actions(), true)
                && $context->can($resource::table(), $action)
                && ($action === 'update' || $action === 'delete' || $resource->authorize($action, null, $context));
        }

        return $out;
    }

    /**
     * The resources the context can read.
     *
     * @return array<string, Resource>
     */
    public function readable(Context $context): array
    {
        return array_filter($this->resources(), fn (Resource $r) => $this->abilities($r, $context)['read']);
    }

    /** The request is for the API (its routes, or an unknown path under its prefix). */
    public function handles(Request $request): bool
    {
        $route = $request->route();
        if (is_object($route) && is_string($route->getName()) && str_starts_with($route->getName(), 'tarandaly-data-api.')) {
            return true;
        }
        $prefix = trim((string) config('tarandaly-data-api.prefix', 'tarandaly'), '/');

        return $request->is($prefix === '' ? 'v1' : $prefix.'/v1', $prefix === '' ? 'v1/*' : $prefix.'/v1/*');
    }

    /**
     * Records a change made outside Eloquent's events (mass updates, raw SQL), so that clients
     * see it in the change feed.
     *
     * @param  Model|class-string<Resource>|string  $resource  a model, a resource class or a table name
     */
    public function recordChange(Model|string $resource, int|string|null $key = null, string $op = 'upsert', ?string $tenant = null): void
    {
        if ($resource instanceof Model) {
            $found = $this->resourceForModel($resource) ?? throw new InvalidArgumentException('The model ['.$resource::class.'] is not published.');
            $this->recorder->record($found, (string) $resource->getKey(), $op, $found->tenant($resource));

            return;
        }
        $found = $this->resource($resource) ?? (class_exists($resource) ? $this->resourceByClass($resource) : null);
        if ($found === null || $key === null) {
            throw new InvalidArgumentException("Unknown resource [{$resource}] or missing key.");
        }
        $this->recorder->record($found, (string) $key, $op, $tenant);
    }

    /**
     * Runs `$callback` without recording changes (for example a large import). Record what clients
     * must see afterwards with recordChange().
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withoutRecording(callable $callback): mixed
    {
        return $this->recorder->withoutRecording($callback);
    }

    public static function version(): string
    {
        try {
            if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled(self::PACKAGE)) {
                return ltrim(InstalledVersions::getPrettyVersion(self::PACKAGE) ?? '1.0.0', 'v');
            }
        } catch (Throwable) {
            // Not installed through Composer (development checkout).
        }

        return '1.0.0';
    }

    private function resourceByClass(string $class): ?Resource
    {
        foreach ($this->resources() as $resource) {
            if ($resource instanceof $class) {
                return $resource;
            }
        }

        return null;
    }

    /** @return array<string, Resource> */
    private function load(): array
    {
        /** @var list<class-string<Resource>> $classes */
        $classes = (array) config('tarandaly-data-api.resources', []);
        $resources = [];
        foreach ($classes as $class) {
            if (! is_string($class) || ! is_subclass_of($class, Resource::class)) {
                throw new InvalidArgumentException('['.(is_string($class) ? $class : gettype($class)).'] is not a '.Resource::class.'.');
            }
            /** @var Resource $resource */
            $resource = app($class);
            $table = $resource::table();
            if (preg_match(self::TABLE_PATTERN, $table) !== 1) {
                throw new InvalidArgumentException("[{$class}]: invalid table name [{$table}]; set protected static ?string \$table to lowercase letters, digits and underscores.");
            }
            if (isset($resources[$table])) {
                throw new InvalidArgumentException("[{$class}]: the table name [{$table}] is already used by ".$resources[$table]::class.'.');
            }
            $resources[$table] = $resource;
        }
        foreach ($resources as $table => $resource) {
            $this->check($resource, $resources);
        }

        return $resources;
    }

    /**
     * @param  array<string, Resource>  $all
     */
    private function check(Resource $resource, array $all): void
    {
        $class = $resource::class;
        $names = [];
        foreach ($resource->publishedFields() as $field) {
            if (isset($names[$field->name])) {
                throw new InvalidArgumentException("[{$class}]: the field [{$field->name}] is listed twice.");
            }
            $names[$field->name] = true;
            if (in_array($field->kind, [FieldKind::Select, FieldKind::MultiSelect], true) && $field->getOptions() === []) {
                throw new InvalidArgumentException("[{$class}]: the field [{$field->name}] needs options.");
            }
            if ($field->kind === FieldKind::Relation) {
                $related = $field->getRelatedResource();
                $found = array_filter($all, fn (Resource $r) => $related !== null && $r instanceof $related);
                if ($found === []) {
                    throw new InvalidArgumentException("[{$class}]: the relation [{$field->name}] points to [{$related}], which is not published.");
                }
            }
        }
        $title = $resource::title();
        if ($title !== null && ! isset($names[$title]) && $title !== $resource->keyName()) {
            throw new InvalidArgumentException("[{$class}]: the title field [{$title}] is not published.");
        }
        if (! in_array($resource->keyType(), ['integer', 'string', 'uuid'], true)) {
            throw new InvalidArgumentException("[{$class}]: the key type must be integer, string or uuid.");
        }
        foreach ($resource::actions() as $action) {
            if (! in_array($action, ['read', 'create', 'update', 'delete'], true)) {
                throw new InvalidArgumentException("[{$class}]: unknown action [{$action}].");
            }
        }
    }

    /** The table name of the resource a relation field points to. */
    public function relatedTable(Field $field): ?string
    {
        $related = $field->getRelatedResource();
        if ($related === null) {
            return null;
        }
        foreach ($this->resources() as $table => $resource) {
            if ($resource instanceof $related) {
                return $table;
            }
        }

        return null;
    }

    public function relatedResource(Field $field): ?Resource
    {
        $table = $this->relatedTable($field);

        return $table !== null ? $this->resource($table) : null;
    }

    /**
     * The context may write the field: it is not read-only and, for a relation, the context can
     * read the related table (a token never points to records it cannot see).
     */
    public function writable(Resource $resource, Field $field, Context $context): bool
    {
        if ($field->isReadOnly()) {
            return false;
        }
        if ($field->kind !== FieldKind::Relation) {
            return true;
        }
        $related = $this->relatedResource($field);

        return $related !== null && $this->abilities($related, $context)['read'];
    }
}
