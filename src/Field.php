<?php

namespace Tarandaly\DataApi;

use Closure;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * A published field of a resource.
 *
 * Only the fields a resource lists are published, and only the ones that are
 * not read-only can be written: the list is the allowlist of the API.
 *
 *     Field::text('name')->required()->max(120)->searchable()->sortable(),
 *     Field::select('status', ['active' => 'Active', 'blocked' => 'Blocked']),
 *     Field::belongsTo('country_id', CountryResource::class),
 */
final class Field
{
    public const NAME_PATTERN = '/^[A-Za-z][A-Za-z0-9_]{0,63}$/';

    /** The colors an option may have (the palette of the Tarandaly desktop app). */
    public const OPTION_COLORS = [
        'gray', 'red', 'orange', 'amber', 'yellow', 'lime', 'green', 'emerald', 'teal',
        'cyan', 'sky', 'blue', 'indigo', 'violet', 'purple', 'fuchsia', 'pink', 'rose',
    ];

    private string $attribute;

    private ?string $label = null;

    private ?string $description = null;

    private bool $required = false;

    private ?bool $nullable = null;

    private bool $readOnly = false;

    private bool $unique = false;

    private bool $hasDefault = false;

    private mixed $default = null;

    private ?int $maxLength = null;

    private int|float|null $min = null;

    private int|float|null $max = null;

    private ?int $scale = null;

    private string $format = 'plain';

    /** @var list<array{value: string, label: string, color?: string}> */
    private array $options = [];

    /** @var class-string<Resource>|null */
    private ?string $relatedResource = null;

    private ?string $role = null;

    private bool $sortable = false;

    private bool $searchable = false;

    /** @var list<string>|null */
    private ?array $filterable = null;

    /** @var array<int, mixed> */
    private array $rules = [];

    /** @var array<int, mixed> */
    private array $createRules = [];

    /** @var array<int, mixed> */
    private array $updateRules = [];

    /** @var (Closure(Model): mixed)|null */
    private ?Closure $readUsing = null;

    private function __construct(
        public readonly string $name,
        public readonly FieldKind $kind,
    ) {
        if (! preg_match(self::NAME_PATTERN, $name)) {
            throw new InvalidArgumentException("Invalid field name [{$name}]: use letters, digits and underscores, starting with a letter.");
        }
        $this->attribute = $name;
    }

    public static function make(string $name, FieldKind $kind): self
    {
        return new self($name, $kind);
    }

    public static function text(string $name): self
    {
        return new self($name, FieldKind::Text);
    }

    public static function longText(string $name): self
    {
        return new self($name, FieldKind::LongText);
    }

    public static function integer(string $name): self
    {
        return new self($name, FieldKind::Integer);
    }

    public static function decimal(string $name, int $scale = 2): self
    {
        return (new self($name, FieldKind::Decimal))->scale($scale);
    }

    public static function boolean(string $name): self
    {
        return new self($name, FieldKind::Boolean);
    }

    public static function date(string $name): self
    {
        return new self($name, FieldKind::Date);
    }

    public static function dateTime(string $name): self
    {
        return new self($name, FieldKind::DateTime);
    }

    public static function time(string $name): self
    {
        return new self($name, FieldKind::Time);
    }

    /**
     * @param  array<array-key, string|array{value?: string, label?: string, color?: string}>  $options  value => label, or a list of options
     */
    public static function select(string $name, array $options): self
    {
        return (new self($name, FieldKind::Select))->options($options);
    }

    /**
     * @param  array<array-key, string|array{value?: string, label?: string, color?: string}>  $options
     */
    public static function multiSelect(string $name, array $options): self
    {
        return (new self($name, FieldKind::MultiSelect))->options($options);
    }

    public static function email(string $name): self
    {
        return new self($name, FieldKind::Email);
    }

    public static function url(string $name): self
    {
        return new self($name, FieldKind::Url);
    }

    public static function phone(string $name): self
    {
        return new self($name, FieldKind::Phone);
    }

    public static function color(string $name): self
    {
        return new self($name, FieldKind::Color);
    }

    public static function json(string $name): self
    {
        return new self($name, FieldKind::Json);
    }

    /**
     * A many-to-one relation: the field holds the key of a record of another published resource.
     *
     * @param  class-string<Resource>  $resource
     */
    public static function belongsTo(string $name, string $resource): self
    {
        $field = new self($name, FieldKind::Relation);
        $field->relatedResource = $resource;

        return $field;
    }

    // --- Definition ------------------------------------------------------

    /** The model attribute the field reads and writes (default: its name). */
    public function attribute(string $attribute): self
    {
        $this->attribute = $attribute;

        return $this;
    }

    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    public function description(string $description): self
    {
        $this->description = $description;

        return $this;
    }

    /** A value is needed to create a record (and cannot be emptied). */
    public function required(bool $required = true): self
    {
        $this->required = $required;

        return $this;
    }

    public function nullable(bool $nullable = true): self
    {
        $this->nullable = $nullable;

        return $this;
    }

    /** Published but never written through the API. */
    public function readOnly(bool $readOnly = true): self
    {
        $this->readOnly = $readOnly;

        return $this;
    }

    /** No two records may have the same value (checked with a unique rule on the model's table). */
    public function unique(bool $unique = true): self
    {
        $this->unique = $unique;

        return $this;
    }

    public function default(mixed $value): self
    {
        $this->hasDefault = true;
        $this->default = $value;

        return $this;
    }

    public function max(int|float $max): self
    {
        if (in_array($this->kind, [FieldKind::Integer, FieldKind::Decimal], true)) {
            $this->max = $max;
        } else {
            $this->maxLength = (int) $max;
        }

        return $this;
    }

    public function min(int|float $min): self
    {
        $this->min = $min;

        return $this;
    }

    public function scale(int $scale): self
    {
        $this->scale = max(0, min(12, $scale));

        return $this;
    }

    /** `plain` or `markdown` (long text only). */
    public function format(string $format): self
    {
        if (! in_array($format, ['plain', 'markdown'], true)) {
            throw new InvalidArgumentException("Unknown text format [{$format}]: use plain or markdown.");
        }
        $this->format = $format;

        return $this;
    }

    /**
     * @param  array<array-key, string|array{value?: string, label?: string, color?: string}>  $options
     */
    public function options(array $options): self
    {
        $this->options = [];
        foreach ($options as $key => $option) {
            if (is_array($option)) {
                $value = (string) ($option['value'] ?? $key);
                $entry = ['value' => $value, 'label' => (string) ($option['label'] ?? $value)];
                if (isset($option['color'])) {
                    if (! in_array($option['color'], self::OPTION_COLORS, true)) {
                        throw new InvalidArgumentException("Unknown option color [{$option['color']}] in field [{$this->name}]: use one of ".implode(', ', self::OPTION_COLORS).'.');
                    }
                    $entry['color'] = $option['color'];
                }
            } else {
                $value = is_int($key) ? (string) $option : (string) $key;
                $entry = ['value' => $value, 'label' => (string) $option];
            }
            if ($value === '' || mb_strlen($value) > 255) {
                throw new InvalidArgumentException("Option values of field [{$this->name}] must have 1 to 255 characters.");
            }
            $this->options[] = $entry;
        }

        return $this;
    }

    /** The field holds the creation (`created_at`) or last change (`updated_at`) time. */
    public function role(string $role): self
    {
        if (! in_array($role, ['created_at', 'updated_at'], true)) {
            throw new InvalidArgumentException("Unknown field role [{$role}]: use created_at or updated_at.");
        }
        $this->role = $role;

        return $this;
    }

    public function sortable(bool $sortable = true): self
    {
        $this->sortable = $sortable;

        return $this;
    }

    public function searchable(bool $searchable = true): self
    {
        $this->searchable = $searchable;

        return $this;
    }

    /**
     * Lists may filter on the field: with every operator of its kind, or with the given ones.
     *
     * @param  bool|list<string>  $operators
     */
    public function filterable(bool|array $operators = true): self
    {
        if ($operators === false) {
            $this->filterable = null;
        } elseif ($operators === true) {
            $this->filterable = $this->kind->operators();
        } else {
            $unknown = array_diff($operators, $this->kind->operators());
            if ($unknown !== []) {
                throw new InvalidArgumentException('Operators ['.implode(', ', $unknown)."] do not apply to {$this->kind->value} field [{$this->name}].");
            }
            $this->filterable = array_values($operators);
        }

        return $this;
    }

    /**
     * Extra Laravel validation rules, for creations and updates.
     *
     * @param  array<int, mixed>|string  $rules
     */
    public function rules(array|string $rules): self
    {
        $this->rules = array_merge($this->rules, is_string($rules) ? explode('|', $rules) : $rules);

        return $this;
    }

    /** @param array<int, mixed>|string $rules */
    public function createRules(array|string $rules): self
    {
        $this->createRules = array_merge($this->createRules, is_string($rules) ? explode('|', $rules) : $rules);

        return $this;
    }

    /** @param array<int, mixed>|string $rules */
    public function updateRules(array|string $rules): self
    {
        $this->updateRules = array_merge($this->updateRules, is_string($rules) ? explode('|', $rules) : $rules);

        return $this;
    }

    /**
     * A computed, read-only value (not a column: it cannot be sorted, filtered or searched).
     *
     * @param  Closure(Model): mixed  $callback
     */
    public function readUsing(Closure $callback): self
    {
        $this->readUsing = $callback;
        $this->readOnly = true;

        return $this;
    }

    // --- Reading the definition -------------------------------------------

    public function getAttribute(): string
    {
        return $this->attribute;
    }

    public function getLabel(): string
    {
        return $this->label ?? ucfirst(str_replace('_', ' ', preg_replace('/_id$/', '', $this->name) ?? $this->name));
    }

    public function isRequired(): bool
    {
        return $this->required;
    }

    public function isNullable(): bool
    {
        return $this->nullable ?? ! $this->required;
    }

    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    public function isUnique(): bool
    {
        return $this->unique;
    }

    public function hasDefault(): bool
    {
        return $this->hasDefault;
    }

    public function getDefault(): mixed
    {
        return $this->default;
    }

    public function getMaxLength(): ?int
    {
        return $this->maxLength;
    }

    public function getMin(): int|float|null
    {
        return $this->min;
    }

    public function getMax(): int|float|null
    {
        return $this->max;
    }

    public function getScale(): ?int
    {
        return $this->scale;
    }

    /** @return list<array{value: string, label: string, color?: string}> */
    public function getOptions(): array
    {
        return $this->options;
    }

    /** @return list<string> */
    public function optionValues(): array
    {
        return array_map(fn (array $option) => $option['value'], $this->options);
    }

    /** @return class-string<Resource>|null */
    public function getRelatedResource(): ?string
    {
        return $this->relatedResource;
    }

    public function getRole(): ?string
    {
        return $this->role;
    }

    public function isSortable(): bool
    {
        return $this->sortable && $this->isColumn();
    }

    public function isSearchable(): bool
    {
        return $this->searchable && $this->isColumn();
    }

    /** @return list<string> */
    public function getFilterable(): array
    {
        return $this->isColumn() ? ($this->filterable ?? []) : [];
    }

    public function getFormat(): string
    {
        return $this->format;
    }

    /** @return array<int, mixed> */
    public function getRules(): array
    {
        return $this->rules;
    }

    /** @return array<int, mixed> */
    public function getCreateRules(): array
    {
        return $this->createRules;
    }

    /** @return array<int, mixed> */
    public function getUpdateRules(): array
    {
        return $this->updateRules;
    }

    /** The value is a column of the model's table (not computed). */
    public function isColumn(): bool
    {
        return $this->readUsing === null;
    }

    public function read(Model $model): mixed
    {
        return $this->readUsing !== null ? ($this->readUsing)($model) : $model->getAttribute($this->attribute);
    }

    /**
     * The field as the schema describes it.
     *
     * @return array<string, mixed>
     */
    public function toSchema(?string $relatedTable): array
    {
        $schema = [
            'name' => $this->name,
            'label' => $this->getLabel(),
            'kind' => $this->kind->value,
            'required' => $this->required,
            'nullable' => $this->isNullable(),
            'read_only' => $this->readOnly,
        ];
        if ($this->description !== null) {
            $schema['description'] = $this->description;
        }
        if ($this->unique) {
            $schema['unique'] = true;
        }
        if ($this->hasDefault) {
            $schema['default'] = $this->default;
        }
        if ($this->maxLength !== null) {
            $schema['max_length'] = $this->maxLength;
        }
        if ($this->min !== null) {
            $schema['min'] = $this->min;
        }
        if ($this->max !== null) {
            $schema['max'] = $this->max;
        }
        if ($this->kind === FieldKind::Decimal && $this->scale !== null) {
            $schema['scale'] = $this->scale;
        }
        if ($this->kind === FieldKind::LongText) {
            $schema['format'] = $this->format;
        }
        if (in_array($this->kind, [FieldKind::Select, FieldKind::MultiSelect], true)) {
            $schema['options'] = $this->options;
        }
        if ($this->kind === FieldKind::Relation && $relatedTable !== null) {
            $schema['relation'] = ['table' => $relatedTable, 'type' => 'belongs_to'];
        }
        if ($this->role !== null) {
            $schema['role'] = $this->role;
        }
        $schema['sortable'] = $this->isSortable();
        $schema['searchable'] = $this->isSearchable();
        $schema['filterable'] = $this->getFilterable();

        return $schema;
    }
}
