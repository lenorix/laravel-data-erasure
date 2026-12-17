<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Lenorix\LaravelDataErasure\Execution\Executor;
use Throwable;

final class ReplayCommand extends Command
{
    protected $signature = 'erasure:replay
        {--connection= : Only requests about this connection}
        {--since= : Only requests not executed or executed on or after this date (usually the backup date)}';

    protected $description = 'Reapply the effective erasure requests after restoring data from a backup';

    public function handle(Executor $executor): int
    {
        $since = null;

        if (is_string($this->option('since')) && $this->option('since') !== '') {
            try {
                $since = CarbonImmutable::parse($this->option('since'), 'UTC');
            } catch (Throwable) {
                $this->error('The --since date is not valid.');

                return self::FAILURE;
            }
        }

        $connection = $this->option('connection');

        return ProcessCommand::report(
            $this,
            $executor->replay(is_string($connection) && $connection !== '' ? $connection : null, $since),
            true,
        );
    }
}
