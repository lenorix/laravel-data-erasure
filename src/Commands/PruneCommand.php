<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Commands;

use Illuminate\Console\Command;
use Lenorix\LaravelDataErasure\Retention\Pruner;

final class PruneCommand extends Command
{
    protected $signature = 'erasure:prune {--dry-run : Only count the requests that would be removed}';

    protected $description = 'Physically remove the finished erasure requests whose retention has expired';

    public function handle(Pruner $pruner): int
    {
        $result = $pruner->prune((bool) $this->option('dry-run'));

        if ($result->dryRun) {
            $this->info("{$result->eligible} request(s) would be removed. Nothing was changed.");

            return self::SUCCESS;
        }

        $this->info("Removed {$result->deleted} request(s) from the database and {$result->journalRemoved} from {$result->journalsCompacted} journal(s).");

        foreach ($result->errors as $error) {
            $this->error($error);
        }

        return $result->hasErrors() ? self::FAILURE : self::SUCCESS;
    }
}
