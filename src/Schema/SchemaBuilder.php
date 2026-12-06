<?php

namespace Tarandaly\DataApi\Schema;

use Tarandaly\DataApi\Context;
use Tarandaly\DataApi\DataApi;
use Tarandaly\DataApi\Field;
use Tarandaly\DataApi\FieldKind;
use Tarandaly\DataApi\Resource;

/**
 * Builds the schema a context sees: only the tables it can read, with its abilities.
 */
final class SchemaBuilder
{
    public function __construct(private readonly DataApi $api) {}

    /**
     * @return array{version: string, tables: list<array<string, mixed>>}
     */
    public function build(Context $context): array
    {
        $tables = [];
        foreach ($this->api->readable($context) as $resource) {
            $tables[] = $this->table($resource, $context);
        }
        $version = substr(hash('sha256', (string) json_encode($tables, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)), 0, 20);

        return ['version' => $version, 'tables' => $tables];
    }

    /**
     * @return array<string, mixed>
     */
    private function table(Resource $resource, Context $context): array
    {
        $fields = [];
        $search = false;
        foreach ($resource->publishedFields() as $field) {
            $fields[] = $this->field($resource, $field, $context);
            $search = $search || $field->isSearchable();
        }
        $table = ['name' => $resource::table(), 'label' => $resource::label()];
        if ($resource::description() !== null) {
            $table['description'] = $resource::description();
        }
        $table['key'] = ['name' => $resource->keyName(), 'type' => $resource->keyType()];
        if ($resource::title() !== null) {
            $table['title'] = $resource::title();
        }
        $table['search'] = $search;
        $table['abilities'] = $this->api->abilities($resource, $context);
        $table['fields'] = $fields;

        return $table;
    }

    /**
     * @return array<string, mixed>
     */
    private function field(Resource $resource, Field $field, Context $context): array
    {
        if ($field->kind !== FieldKind::Relation) {
            return $field->toSchema(null);
        }
        $related = $this->api->relatedResource($field);
        if ($related !== null && $this->api->abilities($related, $context)['read']) {
            return $field->toSchema($related::table());
        }
        // The token cannot read the related table: the field shows the key only, read-only, and
        // does not name the table.
        $schema = $field->toSchema(null);
        $schema['kind'] = $related?->keyType() === 'integer' ? FieldKind::Integer->value : FieldKind::Text->value;
        $schema['read_only'] = true;

        return $schema;
    }
}
