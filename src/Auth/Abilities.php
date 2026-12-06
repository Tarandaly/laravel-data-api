<?php

namespace Tarandaly\DataApi\Auth;

use InvalidArgumentException;

/**
 * Abilities of a token: `<table|*>:<read|create|update|delete|write|*>`, or `*` for everything.
 * `write` means create and update. Abilities only narrow what the resources and policies allow.
 */
final class Abilities
{
    public const ACTIONS = ['read', 'create', 'update', 'delete'];

    private const PATTERN = '/^(\*|[a-z][a-z0-9_]{0,63})(:(\*|read|create|update|delete|write))?$/';

    /** @var list<string> */
    private array $abilities;

    /**
     * @param  list<string>  $abilities
     */
    public function __construct(array $abilities)
    {
        $this->abilities = array_values(array_filter($abilities, fn ($a) => is_string($a) && preg_match(self::PATTERN, $a) === 1));
    }

    /**
     * Checks and normalizes abilities given by a developer (`customers` means `customers:*`).
     *
     * @param  list<string>  $abilities
     * @return list<string>
     */
    public static function normalize(array $abilities): array
    {
        $normalized = [];
        foreach ($abilities as $ability) {
            $ability = strtolower(trim($ability));
            if ($ability === '') {
                continue;
            }
            if (preg_match(self::PATTERN, $ability) !== 1) {
                throw new InvalidArgumentException("Invalid ability [{$ability}]: use <table|*>:<read|create|update|delete|write|*>, or *.");
            }
            if ($ability !== '*' && ! str_contains($ability, ':')) {
                $ability .= ':*';
            }
            $normalized[] = $ability;
        }
        if ($normalized === []) {
            throw new InvalidArgumentException('A token needs at least one ability.');
        }

        return array_values(array_unique($normalized));
    }

    public function allows(string $table, string $action): bool
    {
        foreach ($this->abilities as $ability) {
            if ($ability === '*') {
                return true;
            }
            [$scope, $granted] = array_pad(explode(':', $ability, 2), 2, '*');
            if ($scope !== '*' && $scope !== $table) {
                continue;
            }
            if ($granted === '*' || $granted === $action) {
                return true;
            }
            if ($granted === 'write' && in_array($action, ['create', 'update'], true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public function all(): array
    {
        return $this->abilities;
    }
}
