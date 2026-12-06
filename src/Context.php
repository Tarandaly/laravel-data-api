<?php

namespace Tarandaly\DataApi;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Tarandaly\DataApi\Auth\Abilities;
use Tarandaly\DataApi\Auth\Token;
use Tarandaly\DataApi\Http\Problem;
use Tarandaly\DataApi\Http\ProblemException;

/**
 * Who is calling: the token, the user it acts as (if any) and the request.
 */
final class Context
{
    public readonly Abilities $abilities;

    public function __construct(
        public readonly Token $token,
        public readonly ?Authenticatable $user,
        public readonly ?Request $request = null,
    ) {
        $this->abilities = new Abilities($token->abilityList());
    }

    /** The context the authentication middleware attached to the request. */
    public static function of(Request $request): self
    {
        $context = $request->attributes->get(self::class);
        if (! $context instanceof self) {
            throw new ProblemException(Problem::unauthenticated());
        }

        return $context;
    }

    /** The tenant the token is bound to, if any. */
    public function tenant(): ?string
    {
        return $this->token->tenant;
    }

    /** The token's abilities allow `$action` on `$table` (the resource and policies are checked separately). */
    public function can(string $table, string $action): bool
    {
        return $this->abilities->allows($table, $action);
    }
}
