<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Commands;

use Illuminate\Console\Command;
use Lenorix\LaravelDataErasure\Retention\Pruner;

final class PruneCommand extends Command
{
    protected $signature = 'erasure:prune {--dry-run : Show what would be removed, with the same rules, without changing anything}';

    protected $description = 'Physically remove the finished erasure requests whose retention has expired';

    public function handle(Pruner $pruner): int
    {
        $result = $pruner->prune((bool) $this->option('dry-run'));

        if ($result->paused) {
            $this->warn('An import is running: nothing was pruned. The next run will do it.');

            return self::SUCCESS;
        }

        if ($result->dryRun) {
            $this->info("Dry run: {$result->deleted} request(s) would be removed from the database and {$result->journalRemoved} from {$result->journalsCompacted} journal(s). Nothing was changed.");

            foreach ($result->errors as $error) {
                $this->error($error);
            }

            return $result->hasErrors() ? self::FAILURE : self::SUCCESS;
        }

        $this->info("Removed {$result->deleted} request(s) from the database and {$result->journalRemoved} from {$result->journalsCompacted} journal(s).");

        foreach ($result->errors as $error) {
            $this->error($error);
        }

        return $result->hasErrors() ? self::FAILURE : self::SUCCESS;
    }
}
