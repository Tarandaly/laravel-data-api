<?php

namespace Tarandaly\DataApi\Records;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Stringable;
use Tarandaly\DataApi\Field;
use Tarandaly\DataApi\FieldKind;
use Throwable;
use UnitEnum;

/**
 * Converts values between the model and the wire format of each field kind (section 7 of the
 * specification): dates as `YYYY-MM-DD`, instants in UTC, decimals as strings...
 */
final class Values
{
    /** The value of a model attribute as the API sends it. */
    public static function toWire(Field $field, mixed $raw, bool $integerKeys = true): mixed
    {
        if ($raw instanceof BackedEnum) {
            $raw = $raw->value;
        } elseif ($raw instanceof UnitEnum) {
            $raw = $raw->name;
        }
        if ($raw === null) {
            return $field->kind === FieldKind::MultiSelect ? [] : null;
        }

        return match ($field->kind) {
            FieldKind::Text, FieldKind::LongText, FieldKind::Email, FieldKind::Url,
            FieldKind::Phone, FieldKind::Color, FieldKind::Select => self::text($raw),
            FieldKind::Integer => is_numeric($raw) ? (int) $raw : null,
            FieldKind::Decimal => self::decimal($raw, $field->getScale()),
            FieldKind::Boolean => (bool) $raw,
            FieldKind::Date => self::date($raw),
            FieldKind::DateTime => self::dateTime($raw),
            FieldKind::Time => self::time($raw),
            FieldKind::MultiSelect => self::list($raw),
            FieldKind::Json => self::json($raw),
            FieldKind::Relation => self::key($raw, $integerKeys),
        };
    }

    /** A validated wire value as the model attribute stores it. */
    public static function toAttribute(Field $field, mixed $value, Model $model): mixed
    {
        if ($value === null) {
            return null;
        }
        $attribute = $field->getAttribute();

        return match ($field->kind) {
            FieldKind::Integer => (int) $value,
            FieldKind::Decimal => is_string($value) ? trim($value) : $value,
            FieldKind::Boolean => filter_var($value, FILTER_VALIDATE_BOOLEAN),
            FieldKind::Date => substr((string) $value, 0, 10),
            FieldKind::DateTime => Carbon::parse((string) $value, 'UTC')->setTimezone((string) config('app.timezone', 'UTC')),
            FieldKind::Time => self::time($value),
            FieldKind::MultiSelect, FieldKind::Json => self::structured($model, $attribute, $value),
            FieldKind::Relation => $value,
            default => is_string($value) ? $value : (string) json_encode($value),
        };
    }

    private static function text(mixed $raw): ?string
    {
        if (is_scalar($raw) || $raw instanceof Stringable) {
            return (string) $raw;
        }

        return json_encode($raw, JSON_UNESCAPED_UNICODE) ?: null;
    }

    private static function decimal(mixed $raw, ?int $scale): ?string
    {
        if (! is_numeric($raw)) {
            return null;
        }
        if ($scale === null) {
            return is_string($raw) ? trim($raw) : (string) $raw;
        }
        if (is_string($raw) && preg_match('/^(-?\d+)(?:\.(\d*))?$/', trim($raw), $m) === 1) {
            $decimals = $m[2] ?? '';
            if (strlen($decimals) <= $scale) {
                return $scale === 0 ? $m[1] : $m[1].'.'.str_pad($decimals, $scale, '0');
            }
        }

        return number_format((float) $raw, $scale, '.', '');
    }

    private static function date(mixed $raw): ?string
    {
        if ($raw instanceof DateTimeInterface) {
            return $raw->format('Y-m-d');
        }
        $text = (string) $raw;

        return preg_match('/^\d{4}-\d{2}-\d{2}/', $text) === 1 ? substr($text, 0, 10) : null;
    }

    private static function dateTime(mixed $raw): ?string
    {
        try {
            $moment = $raw instanceof DateTimeInterface
                ? Carbon::instance($raw)
                : Carbon::parse((string) $raw, (string) config('app.timezone', 'UTC'));

            return $moment->utc()->format('Y-m-d\TH:i:s\Z');
        } catch (Throwable) {
            return null;
        }
    }

    private static function time(mixed $raw): ?string
    {
        if ($raw instanceof DateTimeInterface) {
            return $raw->format('H:i:s');
        }
        if (preg_match('/^(\d{2}):(\d{2})(?::(\d{2}))?/', (string) $raw, $m) === 1) {
            return $m[1].':'.$m[2].':'.($m[3] ?? '00');
        }

        return null;
    }

    /** @return list<string> */
    private static function list(mixed $raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : ($raw === '' ? [] : explode(',', $raw));
        }
        if ($raw instanceof Collection) {
            $raw = $raw->all();
        }
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_map(fn ($v) => (string) ($v instanceof BackedEnum ? $v->value : $v), array_filter($raw, fn ($v) => is_scalar($v) || $v instanceof BackedEnum)));
    }

    private static function json(mixed $raw): mixed
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);

            return json_last_error() === JSON_ERROR_NONE ? $decoded : $raw;
        }
        if ($raw instanceof Arrayable) {
            return $raw->toArray();
        }
        if ($raw instanceof \JsonSerializable) {
            return $raw->jsonSerialize();
        }

        return $raw;
    }

    private static function key(mixed $raw, bool $integer): int|string|null
    {
        if (is_int($raw)) {
            return $raw;
        }
        $text = (string) $raw;
        if ($integer && preg_match('/^-?\d+$/', $text) === 1) {
            return (int) $text;
        }

        return $text === '' ? null : $text;
    }

    /** Arrays go to attributes cast as arrays as they are, to other attributes as JSON text. */
    private static function structured(Model $model, string $attribute, mixed $value): mixed
    {
        if ($model->hasCast($attribute, ['array', 'json', 'object', 'collection', 'encrypted:array', 'encrypted:collection', 'encrypted:json', 'encrypted:object', 'json:unicode'])) {
            return $value;
        }

        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
