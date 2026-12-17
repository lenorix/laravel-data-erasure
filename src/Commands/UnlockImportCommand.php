<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Commands;

use Illuminate\Console\Command;
use Lenorix\LaravelDataErasure\Support\ImportLock;

final class UnlockImportCommand extends Command
{
    protected $signature = 'erasure:import-unlock {--force : Do not ask for confirmation}';

    protected $description = 'Release the import lock left behind by an import that was killed';

    public function handle(ImportLock $lock): int
    {
        if (! $lock->held()) {
            $this->info('No import is holding the lock: nothing to release.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('The import lock is held. Release it only if the import was killed, not if it is still running. Release it?')) {
            $this->warn('The lock was left as it was.');

            return self::FAILURE;
        }

        $lock->forceRelease();

        $this->info('The import lock was released. Run the import again if it did not finish.');

        return self::SUCCESS;
    }
}
