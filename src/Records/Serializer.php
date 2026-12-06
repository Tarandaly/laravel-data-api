<?php

namespace Tarandaly\DataApi\Records;

use Illuminate\Database\Eloquent\Model;
use Tarandaly\DataApi\DataApi;
use Tarandaly\DataApi\FieldKind;
use Tarandaly\DataApi\Resource;

/**
 * Builds the records the API sends: the key, `_version` and the published fields.
 *
 * `_version` is a hash of the key and every published value, so it changes whenever a value a
 * client can see changes, whoever changed it (also outside Eloquent): a strong validator.
 */
final class Serializer
{
    public function __construct(private readonly DataApi $api) {}

    /**
     * @param  list<string>|null  $only  the fields to include (null: every field)
     * @return array<string, mixed>
     */
    public function record(Resource $resource, Model $model, ?array $only = null): array
    {
        $values = $this->values($resource, $model);
        $out = [
            $resource->keyName() => $this->key($resource, $model),
            '_version' => $this->hash($this->key($resource, $model), $values),
        ];
        foreach ($values as $name => $value) {
            if ($only === null || in_array($name, $only, true)) {
                $out[$name] = $value;
            }
        }

        return $out;
    }

    public function key(Resource $resource, Model $model): int|string
    {
        $key = $model->getKey();

        return $resource->keyType() === 'integer' && is_numeric($key) ? (int) $key : (string) $key;
    }

    public function version(Resource $resource, Model $model): string
    {
        return $this->hash($this->key($resource, $model), $this->values($resource, $model));
    }

    /**
     * Every published value, by field name.
     *
     * @return array<string, mixed>
     */
    public function values(Resource $resource, Model $model): array
    {
        $values = [];
        foreach ($resource->publishedFields() as $field) {
            $integerKeys = true;
            if ($field->kind === FieldKind::Relation) {
                $integerKeys = ($this->api->relatedResource($field)?->keyType() ?? 'integer') === 'integer';
            }
            $values[$field->name] = Values::toWire($field, $field->read($model), $integerKeys);
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function hash(int|string $key, array $values): string
    {
        $payload = json_encode([$key, $values], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);

        return substr(hash('sha256', (string) $payload), 0, 20);
    }
}
