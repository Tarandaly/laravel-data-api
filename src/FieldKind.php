<?php

namespace Tarandaly\DataApi;

/**
 * The kinds of values of the Tarandaly Data API (section 7 of the specification).
 */
enum FieldKind: string
{
    case Text = 'text';
    case LongText = 'long_text';
    case Integer = 'integer';
    case Decimal = 'decimal';
    case Boolean = 'boolean';
    case Date = 'date';
    case DateTime = 'date_time';
    case Time = 'time';
    case Select = 'select';
    case MultiSelect = 'multi_select';
    case Email = 'email';
    case Url = 'url';
    case Phone = 'phone';
    case Color = 'color';
    case Json = 'json';
    case Relation = 'relation';

    /**
     * Filter operators that make sense for the kind (a field offers them when it is filterable).
     *
     * @return list<string>
     */
    public function operators(): array
    {
        return match ($this) {
            self::Text, self::LongText, self::Email, self::Url, self::Phone => [
                'eq', 'neq', 'contains', 'starts_with', 'ends_with', 'in', 'not_in', 'empty', 'not_empty',
            ],
            self::Integer, self::Decimal, self::Date, self::DateTime, self::Time => [
                'eq', 'neq', 'lt', 'lte', 'gt', 'gte', 'between', 'in', 'not_in', 'empty', 'not_empty',
            ],
            self::Boolean => ['eq', 'neq', 'empty', 'not_empty'],
            self::Select, self::Color => ['eq', 'neq', 'in', 'not_in', 'empty', 'not_empty'],
            self::MultiSelect => ['contains', 'empty', 'not_empty'],
            self::Relation => ['eq', 'neq', 'in', 'not_in', 'empty', 'not_empty'],
            self::Json => ['empty', 'not_empty'],
        };
    }

    /**
     * Kinds whose values are compared as text (search, `contains`...).
     */
    public function isTextual(): bool
    {
        return in_array($this, [self::Text, self::LongText, self::Email, self::Url, self::Phone], true);
    }
}
