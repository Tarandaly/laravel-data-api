<?php

namespace Tarandaly\DataApi\Console;

use BackedEnum;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Writes a starting Resource for a model from its table's columns. Hidden attributes and columns
 * with secret-looking names are left out: nothing is published until a developer lists it.
 */
#[AsCommand(name: 'tarandaly:resource')]
final class ResourceCommand extends Command
{
    private const SECRET = '/(password|passwd|secret|token|remember|two_factor|2fa|otp|api_key|apikey|private|salt|hash)/i';

    protected $signature = 'tarandaly:resource
        {model : The model, for example Customer or App\\Models\\Customer}
        {--table= : The table name in the API (default: the model\'s table)}
        {--force : Overwrite an existing file}';

    protected $description = 'Create a Tarandaly resource for a model, with fields read from its table';

    public function handle(Filesystem $files): int
    {
        $argument = $this->argument('model');
        $class = is_string($argument) ? $this->modelClass($argument) : null;
        if ($class === null) {
            $this->components->error('Model not found: give its class, for example App\\Models\\Customer.');

            return self::FAILURE;
        }
        /** @var Model $model */
        $model = new $class;
        $short = class_basename($class);
        $resourceClass = $short.'Resource';
        $path = app_path('Tarandaly/'.$resourceClass.'.php');
        if ($files->exists($path) && ! $this->option('force')) {
            $this->components->error("[{$path}] already exists (use --force to overwrite).");

            return self::FAILURE;
        }

        try {
            $columns = Schema::connection($model->getConnectionName())->getColumns($model->getTable());
        } catch (Throwable $e) {
            $this->components->error('Cannot read the table ['.$model->getTable().']: '.$e->getMessage());

            return self::FAILURE;
        }
        if ($columns === []) {
            $this->components->error('The table ['.$model->getTable().'] does not exist or has no columns. Run the migrations first.');

            return self::FAILURE;
        }

        [$lines, $skipped, $names] = $this->fields($model, $columns);
        $title = null;
        foreach (['name', 'title', 'label', 'full_name', 'display_name', 'subject', 'email', 'code'] as $candidate) {
            if (in_array($candidate, $names, true)) {
                $title = $candidate;
                break;
            }
        }
        $table = $this->option('table');
        $table = is_string($table) && $table !== '' ? $table : Str::snake($model->getTable());

        $stub = $files->exists(base_path('stubs/tarandaly-resource.stub'))
            ? $files->get(base_path('stubs/tarandaly-resource.stub'))
            : $files->get(__DIR__.'/../../stubs/resource.stub');
        $code = str_replace(
            ['{{ namespace }}', '{{ modelClass }}', '{{ model }}', '{{ class }}', '{{ table }}', '{{ title }}', '{{ fields }}'],
            [app()->getNamespace().'Tarandaly', ltrim($class, '\\'), $short, $resourceClass, $table, $title !== null ? "'{$title}'" : 'null', implode("\n", $lines)],
            $stub,
        );
        $files->ensureDirectoryExists(dirname($path));
        $files->put($path, $code);

        $this->components->info("Resource created: {$path}");
        if ($skipped !== []) {
            $this->components->warn('Left out (hidden or secret-looking): '.implode(', ', $skipped).'.');
        }
        $this->components->bulletList([
            'Review the fields: remove what clients must not see, mark what they must not change as ->readOnly()',
            'Add '.app()->getNamespace().'Tarandaly\\'.$resourceClass.'::class to resources in config/tarandaly-data-api.php',
        ]);

        return self::SUCCESS;
    }

    /** @return class-string<Model>|null */
    private function modelClass(string $name): ?string
    {
        $name = ltrim(str_replace('/', '\\', $name), '\\');
        foreach ([$name, app()->getNamespace().'Models\\'.$name, app()->getNamespace().$name] as $candidate) {
            if (class_exists($candidate) && is_subclass_of($candidate, Model::class)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $columns
     * @return array{0: list<string>, 1: list<string>, 2: list<string>}
     */
    private function fields(Model $model, array $columns): array
    {
        $hidden = $model->getHidden();
        $casts = $model->getCasts();
        $lines = [];
        $skipped = [];
        $names = [];
        foreach ($columns as $column) {
            $name = (string) $column['name'];
            if ($name === $model->getKeyName() || $name === 'deleted_at') {
                continue;
            }
            if (in_array($name, $hidden, true) || preg_match(self::SECRET, $name) === 1 || preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $name) !== 1) {
                $skipped[] = $name;

                continue;
            }
            $names[] = $name;
            $lines[] = '            '.$this->append($this->field($name, $column, $casts[$name] ?? null), ',');
        }

        return [$lines, $skipped, $names];
    }

    /**
     * @param  array<string, mixed>  $column
     */
    private function field(string $name, array $column, ?string $cast): string
    {
        $type = strtolower((string) ($column['type'] ?? ''));
        $typeName = strtolower((string) ($column['type_name'] ?? $type));
        $nullable = (bool) ($column['nullable'] ?? true);
        $hasDefault = ($column['default'] ?? null) !== null;

        if ($name === 'created_at' || $name === 'updated_at') {
            return "Field::dateTime('{$name}')->readOnly()->role('{$name}')->sortable()->filterable()";
        }

        $definition = match (true) {
            $cast !== null && enum_exists($cast) && is_subclass_of($cast, BackedEnum::class) => $this->enumField($name, $cast),
            in_array($cast, ['array', 'json', 'object', 'collection', 'json:unicode'], true) || in_array($typeName, ['json', 'jsonb'], true) => "Field::json('{$name}')",
            $cast === 'boolean' || $cast === 'bool' || in_array($typeName, ['boolean', 'bool', 'bit'], true) || $type === 'tinyint(1)' => "Field::boolean('{$name}')->filterable()",
            in_array($typeName, ['decimal', 'numeric', 'float', 'double', 'real', 'money'], true) || str_starts_with((string) $cast, 'decimal') => "Field::decimal('{$name}', ".$this->scale($type, $cast).')->sortable()->filterable()',
            in_array($typeName, ['int', 'integer', 'bigint', 'smallint', 'mediumint', 'tinyint', 'int2', 'int4', 'int8'], true) => str_ends_with($name, '_id')
                ? "Field::integer('{$name}')->filterable() // A relation? Field::belongsTo('{$name}', ".Str::studly(Str::beforeLast($name, '_id')).'Resource::class)'
                : "Field::integer('{$name}')->sortable()->filterable()",
            $typeName === 'date' || $cast === 'date' || $cast === 'immutable_date' => "Field::date('{$name}')->sortable()->filterable()",
            in_array($typeName, ['datetime', 'timestamp', 'timestamptz', 'datetime2', 'datetimeoffset'], true) => "Field::dateTime('{$name}')->sortable()->filterable()",
            in_array($typeName, ['time', 'timetz'], true) => "Field::time('{$name}')->sortable()->filterable()",
            $typeName === 'enum' => $this->enumColumn($name, $type),
            in_array($typeName, ['text', 'mediumtext', 'longtext', 'tinytext', 'clob'], true) => "Field::longText('{$name}')",
            default => $this->textField($name, $type),
        };

        if (! $nullable && ! $hasDefault) {
            $definition = $this->append($definition, '->required()');
        }

        return $definition;
    }

    private function textField(string $name, string $type): string
    {
        $method = match (true) {
            str_contains($name, 'email') => 'email',
            str_contains($name, 'url') || str_contains($name, 'website') || str_contains($name, 'link') => 'url',
            str_contains($name, 'phone') || str_contains($name, 'mobile') || $name === 'tel' => 'phone',
            str_contains($name, 'color') || str_contains($name, 'colour') => 'color',
            default => 'text',
        };
        $definition = "Field::{$method}('{$name}')";
        if (preg_match('/\((\d+)\)/', $type, $m) === 1 && in_array($method, ['text', 'email', 'phone'], true)) {
            $definition .= '->max('.$m[1].')';
        }

        return $definition.($method === 'color' ? '' : '->searchable()->sortable()->filterable()');
    }

    /** @param class-string<BackedEnum> $enum */
    private function enumField(string $name, string $enum): string
    {
        $options = [];
        foreach ($enum::cases() as $case) {
            $value = (string) $case->value;
            $options[] = var_export($value, true).' => '.var_export(Str::headline($value), true);
        }

        return "Field::select('{$name}', [".implode(', ', $options).'])->filterable()';
    }

    private function enumColumn(string $name, string $type): string
    {
        preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $type, $m);
        $options = array_map(fn ($v) => var_export($v, true).' => '.var_export(Str::headline($v), true), $m[1]);

        return $options === []
            ? "Field::text('{$name}')->filterable()"
            : "Field::select('{$name}', [".implode(', ', $options).'])->filterable()';
    }

    private function scale(string $type, ?string $cast): int
    {
        if ($cast !== null && preg_match('/^decimal:(\d+)$/', $cast, $m) === 1) {
            return (int) $m[1];
        }
        if (preg_match('/\(\s*\d+\s*,\s*(\d+)\s*\)/', $type, $m) === 1) {
            return (int) $m[1];
        }

        return 2;
    }

    /** Appends a call before a trailing comment, if any. */
    private function append(string $definition, string $call): string
    {
        $comment = strpos($definition, ' //');
        if ($comment === false) {
            return $definition.$call;
        }

        return substr($definition, 0, $comment).$call.substr($definition, $comment);
    }
}
