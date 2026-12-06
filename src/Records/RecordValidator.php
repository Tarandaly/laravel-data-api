<?php

namespace Tarandaly\DataApi\Records;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Tarandaly\DataApi\Context;
use Tarandaly\DataApi\DataApi;
use Tarandaly\DataApi\Field;
use Tarandaly\DataApi\FieldKind;
use Tarandaly\DataApi\Http\ProblemException;
use Tarandaly\DataApi\Resource;

/**
 * Validates written values: only published, writable fields are accepted (the allowlist), each
 * value is checked for its kind and limits, then the resource's own rules run.
 */
final class RecordValidator
{
    private const SAFE_INTEGER = 9007199254740991;

    public function __construct(private readonly DataApi $api) {}

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed> the validated values of writable fields only
     */
    public function validate(Resource $resource, array $data, Context $context, ?Model $record): array
    {
        $creating = $record === null;
        $errors = [];
        foreach ($data as $name => $value) {
            if (! is_string($name)) {
                $errors['_'][] = 'Values must be given by field name.';

                continue;
            }
            if ($name === $resource->keyName() || $name === '_version') {
                $errors[$name][] = 'This value is set by the server.';

                continue;
            }
            $field = $resource->field($name);
            if ($field === null) {
                $errors[$name][] = 'This field does not exist.';
            } elseif (! $this->api->writable($resource, $field, $context)) {
                $errors[$name][] = 'This field is read-only.';
            }
        }
        if ($errors !== []) {
            throw ProblemException::validation($errors);
        }

        $rules = [];
        $writable = [];
        foreach ($resource->publishedFields() as $field) {
            if (! $this->api->writable($resource, $field, $context) || (! $creating && ! array_key_exists($field->name, $data))) {
                continue;
            }
            $writable[] = $field->name;
            $rules[$field->name] = $this->rules($resource, $field, $context, $record);
            if ($field->kind === FieldKind::MultiSelect) {
                $rules[$field->name.'.*'] = ['string', Rule::in($field->optionValues())];
            }
        }
        // The resource's rules come after a field's own rules, which still apply: its kind,
        // limits and `bail`, so that a value of the wrong shape never reaches them.
        foreach ($resource->rules($context, $record) as $key => $extra) {
            $rules[$key] = isset($rules[$key]) ? array_merge($rules[$key], $this->ruleList($extra)) : $extra;
        }

        $validator = Validator::make($data, $rules, $resource->messages(), $resource->attributes());
        if ($validator->fails()) {
            /** @var array<string, list<string>> $messages */
            $messages = array_map('array_values', $validator->errors()->toArray());
            throw ProblemException::validation($this->groupNested($messages));
        }

        return array_intersect_key($validator->validated(), array_flip($writable));
    }

    /**
     * @return array<int, mixed>
     */
    private function rules(Resource $resource, Field $field, Context $context, ?Model $record): array
    {
        $creating = $record === null;
        $rules = [];
        if ($creating) {
            $rules[] = $field->isRequired() && ! $field->hasDefault() ? 'required' : 'sometimes';
        } else {
            $rules[] = 'sometimes';
            if ($field->isRequired()) {
                $rules[] = 'required';
            }
        }
        // Without `nullable`, a null value fails the kind's rule (`string`, `integer`...).
        if ($field->isNullable() && ! $field->isRequired()) {
            $rules[] = 'nullable';
        }

        $max = $field->getMaxLength();
        $min = $field->getMin();
        $maxValue = $field->getMax();
        array_push($rules, ...match ($field->kind) {
            FieldKind::Text, FieldKind::Phone => ['string', 'max:'.($max ?? ($field->kind === FieldKind::Phone ? 50 : 255))],
            FieldKind::LongText => ['string', 'max:'.($max ?? 65535)],
            FieldKind::Email => ['string', 'email:rfc', 'max:'.($max ?? 255)],
            FieldKind::Url => ['string', 'url:http,https', 'max:'.($max ?? 2048)],
            FieldKind::Color => ['string', 'regex:/^#[0-9a-fA-F]{6}([0-9a-fA-F]{2})?$/'],
            FieldKind::Integer => [
                'integer',
                'min:'.($min ?? -self::SAFE_INTEGER),
                'max:'.($maxValue ?? self::SAFE_INTEGER),
            ],
            FieldKind::Decimal => array_values(array_filter([
                'numeric',
                $field->getScale() !== null ? 'decimal:0,'.$field->getScale() : null,
                $min !== null ? 'min:'.$min : null,
                $maxValue !== null ? 'max:'.$maxValue : null,
            ])),
            FieldKind::Boolean => ['boolean'],
            FieldKind::Date => ['date_format:Y-m-d'],
            FieldKind::DateTime => ['string', 'regex:/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d{1,9})?)?(Z|[+-]\d{2}:?\d{2})?$/i', 'date'],
            FieldKind::Time => ['string', 'regex:/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/'],
            FieldKind::Select => ['string', Rule::in($field->optionValues())],
            FieldKind::MultiSelect => ['array', 'list', 'max:'.max(1, count($field->getOptions()))],
            FieldKind::Json => [],
            FieldKind::Relation => $this->relationRules($field, $context),
        });

        if ($field->isUnique() && $field->isColumn()) {
            $model = $resource->newModel();
            $table = $model->getConnectionName() !== null ? $model->getConnectionName().'.'.$model->getTable() : $model->getTable();
            $unique = Rule::unique($table, $field->getAttribute());
            if ($record !== null) {
                $unique->ignore($record->getKey(), $record->getKeyName());
            }
            $rules[] = $unique;
        }

        return array_merge($rules, $field->getRules(), $creating ? $field->getCreateRules() : $field->getUpdateRules());
    }

    /**
     * Rules given as Laravel accepts them for one key: `'a|b'`, a list, or one rule object.
     *
     * @return array<int, mixed>
     */
    private function ruleList(mixed $rules): array
    {
        return match (true) {
            is_string($rules) => explode('|', $rules),
            is_array($rules) => array_values($rules),
            default => [$rules],
        };
    }

    /**
     * The related record must exist and be visible with the token (its scope applies).
     *
     * @return array<int, mixed>
     */
    private function relationRules(Field $field, Context $context): array
    {
        $related = $this->api->relatedResource($field);
        if ($related === null) {
            return ['prohibited'];
        }
        $keyType = $related->keyType();

        // `bail`: a value of the wrong shape stops at its first message and never reaches the
        // query below (PostgreSQL refuses to compare a number or UUID column with other text).
        return [
            'bail',
            ...match ($keyType) {
                'integer' => ['integer', 'min:-'.self::SAFE_INTEGER, 'max:'.self::SAFE_INTEGER],
                'uuid' => ['string', 'uuid'],
                default => ['string', 'max:255'],
            },
            function (string $attribute, mixed $value, Closure $fail) use ($related, $context, $keyType): void {
                if ($value === null) {
                    return;
                }
                if (! Keys::fits($keyType, $value) || ! $related->query($context)->whereKey($value)->exists()) {
                    $fail('The selected :attribute does not exist.');
                }
            },
        ];
    }

    /**
     * Messages of list items (`tags.1`) are given to their field (`tags`).
     *
     * @param  array<string, list<string>>  $messages
     * @return array<string, list<string>>
     */
    private function groupNested(array $messages): array
    {
        $grouped = [];
        foreach ($messages as $key => $list) {
            $name = explode('.', $key, 2)[0];
            $grouped[$name] = array_values(array_unique(array_merge($grouped[$name] ?? [], $list)));
        }

        return $grouped;
    }
}
