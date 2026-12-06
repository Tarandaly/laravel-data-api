<?php

namespace Tarandaly\DataApi\Records;

/**
 * Reads `If-Match` / `If-None-Match` headers: `"v1"`, `W/"v1"`, `v1`, several separated by commas, or `*`.
 */
final class IfMatch
{
    /**
     * @return list<string>|null null when the header is absent; `['*']` for any version
     */
    public static function parse(?string $header): ?array
    {
        if ($header === null || trim($header) === '') {
            return null;
        }
        $versions = [];
        foreach (explode(',', $header) as $part) {
            $part = trim($part);
            if (str_starts_with($part, 'W/')) {
                $part = substr($part, 2);
            }
            $part = trim($part, '"');
            if ($part !== '') {
                $versions[] = $part;
            }
        }

        return $versions;
    }

    /**
     * @param  list<string>  $versions
     */
    public static function matches(array $versions, string $current): bool
    {
        return in_array('*', $versions, true) || in_array($current, $versions, true);
    }

    public static function quote(string $version): string
    {
        return '"'.$version.'"';
    }
}
