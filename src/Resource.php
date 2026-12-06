<?php

namespace Tarandaly\DataApi;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Publishes one Eloquent model as a table of the Tarandaly Data API.
 *
 *     final class CustomerResource extends Resource
 *     {
 *         protected static string $model = Customer::class;
 *         protected static ?string $title = 'name';
 *
 *         public function fields(): array
 *         {
 *             return [
 *                 Field::text('name')->required()->max(120)->searchable()->sortable(),
 *                 Field::email('email')->unique()->filterable(),
 *             ];
 *         }
 *
 *         public function scope(Builder $query, Context $context): void
 *         {
 *             $query->where('team_id', $context->tenant());
 *         }
 *     }
 */
abstract class Resource
{
    /**
     * The Eloquent model.
     *
     * @var class-string<Model>
     */
    protected static string $model;

    /** Name of the table in the API (default: the model's table). */
    protected static ?string $table = null;

    protected static ?string $label = null;

    protected static ?string $description = null;

    /** The field that names a record (shown in relations). */
    protected static ?string $title = null;

    /** `integer`, `string` or `uuid` (default: from the model). */
    protected static ?string $keyType = null;

    /**
     * What the table allows at all (tokens and policies may allow less).
     *
     * @var list<string>
     */
    protected static array $actions = ['read', 'create', 'update', 'delete'];

    /**
     * The published fields, in display order. The model's key is published on its own.
     *
     * @return list<Field>
     */
    abstract public function fields(): array;

    // --- Hooks -----------------------------------------------------------

    /**
     * Limits the records every request of the API can reach (tenancy, soft rules...).
     * Applied to lists, reads, writes, relation checks and the change feed.
     *
     * @param  Builder<Model>  $query
     */
    public function scope(Builder $query, Context $context): void
    {
        //
    }

    /**
     * Whether the request may do `$action` (`read`, `create`, `update`, `delete`) on the table
     * (`$record` null) or on a record. Runs after the token's abilities. By default, the Laravel
     * policy of the model decides when the token acts as a user.
     */
    public function authorize(string $action, ?Model $record, Context $context): bool
    {
        if (! config('tarandaly-data-api.policies', true) || $context->user === null) {
            return true;
        }
        $model = $record ?? static::$model;
        if (Gate::getPolicyFor($model) === null) {
            return true;
        }
        $ability = match ($action) {
            'read' => $record === null ? 'viewAny' : 'view',
            default => $action,
        };

        return Gate::forUser($context->user)->allows($ability, $record ?? static::$model);
    }

    /**
     * The tenant a record belongs to: changes of other tenants are never sent to a token bound to
     * a tenant. Return null when the resource is not split by tenant.
     */
    public function tenant(Model $record): ?string
    {
        return null;
    }

    /**
     * Called before a new record is saved: set what the server owns (tenant, author...).
     *
     * @param  array<string, mixed>  $values  the validated values
     */
    public function creating(Model $record, array $values, Context $context): void
    {
        //
    }

    /**
     * Called before a changed record is saved.
     *
     * @param  array<string, mixed>  $values  the validated values
     */
    public function updating(Model $record, array $values, Context $context): void
    {
        //
    }

    /**
     * Called before a record is deleted. Throw a ProblemException to refuse.
     */
    public function deleting(Model $record, Context $context): void
    {
        //
    }

    /**
     * More Laravel validation rules, by field name or any other key the validator accepts
     * (`tags.*`, `starts_at`...). The rules given for a field are added after its own rules
     * (kind, limits, required, options, related record), which still apply. A relation value
     * of the wrong shape, or whose record does not exist, stops at its first message and
     * never reaches them.
     *
     * @return array<string, mixed>
     */
    public function rules(Context $context, ?Model $record): array
    {
        return [];
    }

    /**
     * Custom validation messages.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [];
    }

    /**
     * Custom attribute names in validation messages (default: the field labels).
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        $names = [];
        foreach ($this->publishedFields() as $field) {
            $names[$field->name] = mb_strtolower($field->getLabel());
        }

        return $names;
    }

    // --- Definition (used by the package) ----------------------------------

    /** @return class-string<Model> */
    public static function model(): string
    {
        return static::$model;
    }

    public static function table(): string
    {
        if (static::$table !== null) {
            return static::$table;
        }

        return Str::snake((new static::$model)->getTable());
    }

    public static function label(): string
    {
        return static::$label ?? Str::headline(static::table());
    }

    public static function description(): ?string
    {
        return static::$description;
    }

    public static function title(): ?string
    {
        return static::$title;
    }

    /** @return list<string> */
    public static function actions(): array
    {
        return static::$actions;
    }

    public function newModel(): Model
    {
        return new static::$model;
    }

    public function keyName(): string
    {
        return $this->newModel()->getKeyName();
    }

    /** `integer`, `string` or `uuid`. */
    public function keyType(): string
    {
        if (static::$keyType !== null) {
            return static::$keyType;
        }
        $model = $this->newModel();
        $traits = class_uses_recursive($model);
        if (in_array(HasUuids::class, $traits, true)) {
            return 'uuid';
        }
        if (in_array(HasUlids::class, $traits, true)) {
            return 'string';
        }

        return in_array($model->getKeyType(), ['int', 'integer'], true) ? 'integer' : 'string';
    }

    /**
     * The fields, without the model's key.
     *
     * @return list<Field>
     */
    public function publishedFields(): array
    {
        $key = $this->keyName();

        return array_values(array_filter($this->fields(), fn (Field $field) => $field->name !== $key));
    }

    public function field(string $name): ?Field
    {
        foreach ($this->publishedFields() as $field) {
            if ($field->name === $name) {
                return $field;
            }
        }

        return null;
    }

    /**
     * The model's query with the resource's scope.
     *
     * @return Builder<Model>
     */
    public function query(Context $context): Builder
    {
        $query = $this->newModel()->newQuery();
        $this->scope($query, $context);

        return $query;
    }
}
