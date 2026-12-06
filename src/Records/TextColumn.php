<?php

namespace Tarandaly\DataApi\Records;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;

/**
 * A column read as text, so that JSON columns (multiple selects, JSON fields) compare with text
 * on every database. The column is quoted by the query grammar.
 */
final class TextColumn implements Expression
{
    public function __construct(
        private readonly string $column,
        private readonly string $driver,
        private readonly bool $structured = true,
    ) {}

    public function getValue(Grammar $grammar): string
    {
        $column = $grammar->wrap($this->column);
        if ($this->driver === 'pgsql') {
            return $column.'::text';
        }
        if (! $this->structured) {
            return $column;
        }

        return match ($this->driver) {
            'mysql', 'mariadb' => 'CAST('.$column.' AS CHAR)',
            'sqlsrv' => 'CAST('.$column.' AS NVARCHAR(MAX))',
            default => $column,
        };
    }
}
