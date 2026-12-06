<?php

namespace Tarandaly\DataApi\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Tarandaly\DataApi\Auth\Abilities;
use Tarandaly\DataApi\Auth\TokenManager;
use Tarandaly\DataApi\DataApi;

#[AsCommand(name: 'tarandaly:token')]
final class TokenCommand extends Command
{
    protected $signature = 'tarandaly:token
        {name : Who uses the token, for example "Front desk PC"}
        {--ability=* : <table|*>:<read|create|update|delete|write|*>; repeat it for several}
        {--tenant= : Bind the token to a tenant: it only sees that tenant\'s records}
        {--user= : The id of the user the token acts as (the models\' policies apply)}
        {--expires= : Days until the token expires (default: never)}';

    protected $description = 'Create a token for the Tarandaly desktop app (shown once)';

    public function handle(TokenManager $tokens, DataApi $api): int
    {
        /** @var list<string> $given */
        $given = array_values(array_filter((array) $this->option('ability'), 'is_string'));
        if ($given === []) {
            $this->components->error('Give at least one ability, for example --ability="customers:*" or --ability="*:read".');

            return self::FAILURE;
        }
        try {
            $abilities = Abilities::normalize($given);
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
        $tables = array_keys($api->resources());
        foreach ($abilities as $ability) {
            $table = explode(':', $ability, 2)[0];
            if ($table !== '*' && ! in_array($table, $tables, true)) {
                $this->components->warn("No published table is named [{$table}] (published: ".($tables === [] ? 'none' : implode(', ', $tables)).').');
            }
        }

        $userId = $this->option('user');
        if (is_string($userId) && $userId !== '' && ! $this->userExists($userId)) {
            $this->components->error("No user has the id [{$userId}].");

            return self::FAILURE;
        }

        $expires = $this->option('expires');
        $expiresAt = null;
        if (is_string($expires) && $expires !== '') {
            if (filter_var($expires, FILTER_VALIDATE_INT) === false || (int) $expires < 1) {
                $this->components->error('--expires is a number of days (1 or more).');

                return self::FAILURE;
            }
            $expiresAt = now()->addDays((int) $expires);
        }

        $tenant = $this->option('tenant');
        $name = $this->argument('name');
        $created = $tokens->create(
            is_string($name) ? $name : 'Token',
            $abilities,
            is_string($tenant) && $tenant !== '' ? $tenant : null,
            is_string($userId) && $userId !== '' ? $userId : null,
            $expiresAt,
        );

        $this->components->info('Token created. Copy it now: it is shown only once and only its hash is stored.');
        $this->line('  <options=bold>'.$created['plain'].'</>');
        $this->newLine();
        $this->components->twoColumnDetail('Address for Tarandaly', self::address());
        $this->components->twoColumnDetail('Abilities', implode(', ', $abilities));
        $this->components->twoColumnDetail('Tenant', $created['token']->tenant ?? '—');
        $this->components->twoColumnDetail('Acts as user', $created['token']->user_id ?? '—');
        $this->components->twoColumnDetail('Expires', $expiresAt?->toDateTimeString() ?? 'never');
        $this->newLine();
        $this->line('  In Tarandaly: Connections (under the Data Manager) → Connect a database → Web app.');
        $this->line('  Paste the address and the token, press Test connection, then save.');
        $this->line('  Then bring each table in with "Import a table…".');

        return self::SUCCESS;
    }

    /** The address users paste into Tarandaly: the API's base, without /v1. */
    public static function address(): string
    {
        $prefix = trim((string) config('tarandaly-data-api.prefix', 'tarandaly'), '/');
        $domain = config('tarandaly-data-api.domain');
        if (is_string($domain) && $domain !== '') {
            return rtrim('https://'.$domain.'/'.$prefix, '/');
        }

        return rtrim(url('/'.$prefix), '/');
    }

    private function userExists(string $id): bool
    {
        $model = config('tarandaly-data-api.user_model') ?? config('auth.providers.users.model');
        if (! is_string($model) || ! is_subclass_of($model, Model::class)) {
            return false;
        }

        return $model::query()->whereKey($id)->exists();
    }
}
