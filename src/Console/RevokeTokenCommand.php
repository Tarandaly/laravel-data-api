<?php

namespace Tarandaly\DataApi\Console;

use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Tarandaly\DataApi\Auth\Token;

#[AsCommand(name: 'tarandaly:token-revoke')]
final class RevokeTokenCommand extends Command
{
    protected $signature = 'tarandaly:token-revoke {id* : The ids of the tokens (see tarandaly:tokens)}';

    protected $description = 'Revoke tokens of the Tarandaly Data API: they stop working at once';

    public function handle(): int
    {
        $ids = array_values(array_filter((array) $this->argument('id'), fn ($id) => is_string($id) && ctype_digit($id)));
        if ($ids === []) {
            $this->components->error('Give the ids of the tokens to revoke.');

            return self::FAILURE;
        }
        $revoked = Token::query()->whereKey($ids)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $this->components->info("{$revoked} token(s) revoked.");

        return self::SUCCESS;
    }
}
