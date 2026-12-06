<?php

namespace Tarandaly\DataApi\Console;

use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'tarandaly:install')]
final class InstallCommand extends Command
{
    protected $signature = 'tarandaly:install';

    protected $description = 'Publish the configuration of the Tarandaly Data API and show the next steps';

    public function handle(): int
    {
        $this->call('vendor:publish', ['--tag' => 'tarandaly-data-api-config']);

        $this->components->info('Next steps:');
        $this->components->bulletList([
            'Create the tables of the package: <options=bold>php artisan migrate</>',
            'Publish a model: <options=bold>php artisan tarandaly:resource Customer</>, then review the generated fields',
            'Add the resource to <options=bold>resources</> in config/tarandaly-data-api.php',
            'Create a token: <options=bold>php artisan tarandaly:token "Front desk PC" --ability="customers:*"</>',
            'In Tarandaly: Connections → Connect a database → Web app, paste '.TokenCommand::address().' and the token, test the connection and save',
            'Then, in Tarandaly, bring each table in with "Import a table…"',
        ]);

        return self::SUCCESS;
    }
}
