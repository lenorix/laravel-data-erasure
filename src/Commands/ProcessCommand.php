<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Commands;

use Illuminate\Console\Command;
use Lenorix\LaravelDataErasure\Execution\ExecutionSummary;
use Lenorix\LaravelDataErasure\Execution\Executor;
use Lenorix\LaravelDataErasure\Recovery\Repairer;

final class ProcessCommand extends Command
{
    protected $signature = 'erasure:process';

    protected $description = 'Execute the pending erasure requests whose effective date has been reached';

    public function handle(Executor $executor, Repairer $repairer): int
    {
        // First, and only when due (a write was left degraded, or every few minutes). It
        // looks at what changed recently. It never holds back the execution: the database
        // decides what is executed, and a cancellation is written there before the journal.
        $repair = $repairer->runIfDue();
        $repairFailed = false;

        if ($repair !== null && $repair->skipped) {
            foreach ($repair->messages as $message) {
                $this->warn($message);
            }
        }

        if ($repair !== null && ! $repair->skipped) {
            if ($repair->repaired() > 0 || $repair->failed > 0 || $repair->conflicts > 0) {
                $this->info("Repaired {$repair->database} in the database and {$repair->journal} in the journal; {$repair->failed} could not be repaired.");

                foreach ($repair->messages as $message) {
                    $this->warn($message);
                }
            }

            if (! $repair->complete()) {
                $repairFailed = true;
                $this->error('The repair did not finish; it will be tried again at the next run.');
            }
        }

        $status = self::report($this, $executor->process());

        return $repairFailed ? self::FAILURE : $status;
    }

    public static function report(Command $command, ExecutionSummary $summary, bool $pausedIsFailure = false): int
    {
        if ($summary->paused) {
            $command->warn('An import is running: execution was paused'.($summary->examined > 0 ? " after {$summary->examined} request(s)" : '').'. '.($pausedIsFailure ? 'Run it again when the import has finished.' : 'The next run will do the rest.'));

            return $pausedIsFailure ? self::FAILURE : self::SUCCESS;
        }

        $command->info("Examined {$summary->examined}: {$summary->executed} executed, {$summary->failed} failed, {$summary->skipped} skipped, {$summary->locked} locked by another process, {$summary->waiting} waiting for an earlier operation of their batch.");

        foreach ($summary->failures as $failure) {
            $command->error($failure);
        }

        foreach ($summary->warnings as $warning) {
            $command->warn($warning);
        }

        return $summary->hasErrors() ? self::FAILURE : self::SUCCESS;
    }
}
