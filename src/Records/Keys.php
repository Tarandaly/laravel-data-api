<?php

namespace Tarandaly\DataApi\Records;

/**
 * Checks a key sent by a client against the key type of its table before the key reaches a
 * query. A key of the wrong shape (text for a numeric key, a number larger than a 64-bit
 * integer, anything but a UUID for a UUID key) matches nothing in SQLite and MySQL, but
 * PostgreSQL refuses the whole query with an error: the request must be answered with a
 * problem (`404`, `422`) instead of a server error.
 *
 * @internal
 */
final class Keys
{
    private const UUID = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';

    /** Keys in addresses (`/records/{id}`) are URL-safe. */
    private const ADDRESS = '/^[A-Za-z0-9._~:@-]{1,255}$/';

    /**
     * The key can be looked up in a key column of this type (`Resource::keyType()`).
     */
    public static function fits(string $type, mixed $key): bool
    {
        return match ($type) {
            'integer' => match (true) {
                is_int($key) => true,
                // JSON numbers such as 5.0 (whole numbers only, within 64 bits).
                is_float($key) => filter_var($key, FILTER_VALIDATE_INT) !== false,
                is_string($key) => preg_match('/^-?\d{1,19}$/', $key) === 1 && filter_var($key, FILTER_VALIDATE_INT) !== false,
                default => false,
            },
            'uuid' => is_string($key) && preg_match(self::UUID, $key) === 1,
            default => is_string($key) && $key !== '' && strlen($key) <= 255,
        };
    }

    /**
     * The key, taken from an address, can name a record of this type.
     */
    public static function fitsAddress(string $type, string $key): bool
    {
        return self::fits($type, $key) && ($type !== 'string' || preg_match(self::ADDRESS, $key) === 1);
    }
}
