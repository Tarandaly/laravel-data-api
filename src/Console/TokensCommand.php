<?php

namespace Tarandaly\DataApi\Console;

use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Tarandaly\DataApi\Auth\Token;

#[AsCommand(name: 'tarandaly:tokens')]
final class TokensCommand extends Command
{
    protected $signature = 'tarandaly:tokens {--all : Include revoked and expired tokens}';

    protected $description = 'List the tokens of the Tarandaly Data API';

    public function handle(): int
    {
        $tokens = Token::query()->orderBy('id')->get()
            ->filter(fn (Token $token) => $this->option('all') || $token->isUsable());
        if ($tokens->isEmpty()) {
            $this->components->info('No tokens yet. Create one with: php artisan tarandaly:token "Front desk PC" --ability="customers:*"');

            return self::SUCCESS;
        }
        $this->table(
            ['ID', 'Name', 'Abilities', 'Tenant', 'User', 'Last used', 'Expires', 'State'],
            $tokens->map(fn (Token $token) => [
                $token->id,
                $token->name,
                implode(', ', $token->abilityList()),
                $token->tenant ?? '—',
                $token->user_id ?? '—',
                $token->last_used_at?->diffForHumans() ?? 'never',
                $token->expires_at?->toDateTimeString() ?? 'never',
                match (true) {
                    $token->revoked_at !== null => 'revoked',
                    ! $token->isUsable() => 'expired',
                    default => 'active',
                },
            ])->all(),
        );

        return self::SUCCESS;
    }
}
