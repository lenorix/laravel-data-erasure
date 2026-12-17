<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Commands;

use Illuminate\Console\Command;
use Lenorix\LaravelDataErasure\Execution\ExecutionSummary;
use Lenorix\LaravelDataErasure\Execution\Executor;

final class ProcessCommand extends Command
{
    protected $signature = 'erasure:process';

    protected $description = 'Execute the pending erasure requests whose effective date has been reached';

    public function handle(Executor $executor): int
    {
        return self::report($this, $executor->process());
    }

    public static function report(Command $command, ExecutionSummary $summary, bool $pausedIsFailure = false): int
    {
        if ($summary->paused) {
            $command->warn('An import is running: execution was paused'.($summary->examined > 0 ? " after {$summary->examined} request(s)" : '').'. '.($pausedIsFailure ? 'Run it again when the import has finished.' : 'The next run will do the rest.'));

            return $pausedIsFailure ? self::FAILURE : self::SUCCESS;
        }

        $command->info("Examined {$summary->examined}: {$summary->executed} executed, {$summary->failed} failed, {$summary->skipped} skipped, {$summary->locked} locked by another process.");

        foreach ($summary->failures as $failure) {
            $command->error($failure);
        }

        return $summary->hasErrors() ? self::FAILURE : self::SUCCESS;
    }
}
