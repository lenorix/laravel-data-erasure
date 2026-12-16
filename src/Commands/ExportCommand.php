<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Commands;

use Illuminate\Console\Command;
use Lenorix\LaravelDataErasure\Recovery\Exporter;
use Throwable;

final class ExportCommand extends Command
{
    protected $signature = 'erasure:export
        {path : File path, or the path inside the disk when --disk is used}
        {--disk= : Laravel disk to write to (for example the one of your backups)}';

    protected $description = 'Export every erasure request as JSONL so it can be kept outside the reach of a restore';

    public function handle(Exporter $exporter): int
    {
        $argument = $this->argument('path');
        $path = is_string($argument) ? $argument : '';
        $disk = $this->option('disk');

        try {
            $count = is_string($disk) && $disk !== ''
                ? $exporter->exportToDisk($disk, $path)
                : $exporter->export($path);
        } catch (Throwable $exception) {
            $this->error("The export failed: {$exception->getMessage()}");

            return self::FAILURE;
        }

        $this->info("Exported {$count} request(s).");

        return self::SUCCESS;
    }
}
