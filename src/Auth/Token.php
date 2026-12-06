<?php

namespace Tarandaly\DataApi\Auth;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A token of a device or an integration. Only the SHA-256 hash of the secret is stored.
 *
 * @property int $id
 * @property string $name
 * @property string $token_hash
 * @property list<string> $abilities
 * @property string|null $tenant
 * @property string|null $user_id
 * @property Carbon|null $last_used_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $revoked_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Token extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['token_hash'];

    public function getConnectionName(): ?string
    {
        return config('tarandaly-data-api.connection') ?? parent::getConnectionName();
    }

    public function getTable(): string
    {
        return config('tarandaly-data-api.tables.tokens', 'tarandaly_tokens');
    }

    protected function casts(): array
    {
        return [
            'abilities' => 'array',
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return list<string> */
    public function abilityList(): array
    {
        $abilities = $this->abilities;

        return is_array($abilities) ? array_values(array_filter($abilities, 'is_string')) : [];
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }
}
