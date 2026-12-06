<?php

namespace Tarandaly\DataApi\Http\Controllers;

use RuntimeException;

/**
 * @internal Stops an atomic batch so that its transaction is rolled back.
 */
final class BatchRolledBack extends RuntimeException
{
    /**
     * @param  int  $index  the operation that failed
     * @param  array<string, mixed>  $result  its result
     */
    public function __construct(
        public readonly int $index,
        public readonly array $result,
    ) {
        parent::__construct('An operation of an atomic batch failed.');
    }
}
