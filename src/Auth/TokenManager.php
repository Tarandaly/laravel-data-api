<?php

namespace Tarandaly\DataApi\Auth;

use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Creates and finds tokens. A token is `tdk_` followed by 48 random letters and digits (about 285
 * bits); only its SHA-256 hash is stored, so a copy of the database does not reveal tokens.
 */
final class TokenManager
{
    public const PREFIX = 'tdk_';

    /**
     * @param  list<string>  $abilities
     * @return array{token: Token, plain: string}
     */
    public function create(
        string $name,
        array $abilities,
        ?string $tenant = null,
        ?string $userId = null,
        ?DateTimeInterface $expiresAt = null,
    ): array {
        $plain = self::PREFIX.Str::random(48);
        $token = new Token;
        $token->forceFill([
            'name' => mb_substr(trim($name), 0, 120),
            'token_hash' => self::hash($plain),
            'abilities' => Abilities::normalize($abilities),
            'tenant' => $tenant,
            'user_id' => $userId,
            'expires_at' => $expiresAt,
        ])->save();

        return ['token' => $token, 'plain' => $plain];
    }

    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /** The usable token of a bearer secret, or null. */
    public function find(string $plain): ?Token
    {
        if (! str_starts_with($plain, self::PREFIX) || strlen($plain) > 200) {
            return null;
        }
        /** @var Token|null $token */
        $token = Token::query()->where('token_hash', self::hash($plain))->first();
        if ($token === null || ! hash_equals($token->token_hash, self::hash($plain)) || ! $token->isUsable()) {
            return null;
        }

        return $token;
    }

    /** The user the token acts as, if any. */
    public function userOf(Token $token): ?Authenticatable
    {
        if ($token->user_id === null) {
            return null;
        }
        /** @var class-string<Model>|null $model */
        $model = config('tarandaly-data-api.user_model') ?? config('auth.providers.users.model');
        if ($model === null || ! class_exists($model)) {
            return null;
        }
        $user = $model::query()->find($token->user_id);

        return $user instanceof Authenticatable ? $user : null;
    }

    /** Remembers when the token was last used (at most once a minute, to spare the database). */
    public function touch(Token $token): void
    {
        if ($token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->saveQuietly();
        }
    }
}
