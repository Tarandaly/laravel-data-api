<?php

namespace Tarandaly\DataApi\Records;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;

/**
 * A case-insensitive `LIKE ? ESCAPE '!'` on a column, the same on SQLite, MySQL, MariaDB,
 * PostgreSQL and SQL Server. The column is a name from a resource's definition, quoted by the
 * query grammar; the pattern is always a bound value.
 */
final class LikeExpression implements Expression
{
    public const ESCAPE = '!';

    public function __construct(
        private readonly string $column,
        private readonly string $driver,
        private readonly bool $structured = false,
    ) {}

    public function getValue(Grammar $grammar): string
    {
        $column = (new TextColumn($this->column, $this->driver, $this->structured))->getValue($grammar);

        return $this->driver === 'pgsql'
            ? $column." ILIKE ? ESCAPE '".self::ESCAPE."'"
            : 'LOWER('.$column.") LIKE ? ESCAPE '".self::ESCAPE."'";
    }

    /** Escapes the wildcards of a text searched literally. */
    public static function escape(string $text): string
    {
        return str_replace(
            [self::ESCAPE, '%', '_'],
            [self::ESCAPE.self::ESCAPE, self::ESCAPE.'%', self::ESCAPE.'_'],
            $text,
        );
    }
}
