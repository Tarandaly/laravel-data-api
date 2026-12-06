<?php

use Tarandaly\DataApi\Records\Keys;

it('checks keys against the key type before they reach a query', function (string $type, mixed $key, bool $fits) {
    expect(Keys::fits($type, $key))->toBe($fits);
})->with([
    'integer' => ['integer', 42, true],
    'integer as text' => ['integer', '-42', true],
    'whole JSON number' => ['integer', 5.0, true],
    'largest 64-bit integer' => ['integer', '9223372036854775807', true],
    'past 64 bits' => ['integer', '9223372036854775808', false],
    'text for a number' => ['integer', 'EG', false],
    'fraction' => ['integer', 1.5, false],
    'spaces' => ['integer', ' 5', false],
    'boolean for a number' => ['integer', true, false],
    'uuid' => ['uuid', '9b2f6c3e-1d4a-4f5b-8c7d-0e1f2a3b4c5d', true],
    'not a uuid' => ['uuid', 'not-a-uuid', false],
    'number for a uuid' => ['uuid', 5, false],
    'string' => ['string', 'EG', true],
    'empty string' => ['string', '', false],
    'number for a string' => ['string', 5, false],
    'string too long' => ['string', str_repeat('a', 256), false],
]);

it('accepts only URL-safe text keys in addresses', function () {
    expect(Keys::fitsAddress('string', 'branch-01'))->toBeTrue()
        ->and(Keys::fitsAddress('string', 'a b'))->toBeFalse()
        ->and(Keys::fitsAddress('integer', '12'))->toBeTrue()
        ->and(Keys::fitsAddress('integer', '12a'))->toBeFalse()
        ->and(Keys::fitsAddress('uuid', '9B2F6C3E-1D4A-4F5B-8C7D-0E1F2A3B4C5D'))->toBeTrue();
});
