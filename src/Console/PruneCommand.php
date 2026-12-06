<?php

namespace Tarandaly\DataApi\Console;

use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Tarandaly\DataApi\Changes\ChangeFeed;
use Tarandaly\DataApi\Records\IdempotencyGuard;

#[AsCommand(name: 'tarandaly:prune')]
final class PruneCommand extends Command
{
    protected $signature = 'tarandaly:prune {--days= : Keep changes of this many days (default: changes.retention_days)}';

    protected $description = 'Remove old changes of the feed and expired idempotency keys';

    public function handle(ChangeFeed $feed, IdempotencyGuard $idempotency): int
    {
        $days = $this->option('days');
        $days = is_string($days) && ctype_digit($days) && (int) $days > 0
            ? (int) $days
            : max(1, (int) config('tarandaly-data-api.changes.retention_days', 30));

        $changes = $feed->prune($days);
        $keys = $idempotency->prune();
        $this->components->info("Removed {$changes} change(s) older than {$days} day(s) and {$keys} expired idempotency key(s).");

        return self::SUCCESS;
    }
}
