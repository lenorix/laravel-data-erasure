<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Commands;

use Illuminate\Console\Command;
use Lenorix\LaravelDataErasure\Exceptions\ConcurrencyException;
use Lenorix\LaravelDataErasure\Exceptions\JournalException;
use Lenorix\LaravelDataErasure\Recovery\Importer;

final class ImportCommand extends Command
{
    protected $signature = 'erasure:import {files* : JSONL files to import and reconcile}';

    protected $description = 'Import and reconcile erasure requests from JSONL files (it does not execute them)';

    public function handle(Importer $importer): int
    {
        $files = array_values(array_filter(
            (array) $this->argument('files'),
            static fn (mixed $file): bool => is_string($file),
        ));

        try {
            $result = $importer->import($files);
        } catch (JournalException|ConcurrencyException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->table(['Metric', 'Count'], collect($result->toArray())->map(fn (int $count, string $metric) => [$metric, $count])->values()->all());

        foreach ($result->messages as $message) {
            $this->line($message);
        }

        if ($result->warnings > 0) {
            $this->warn("{$result->warnings} request(s) are executed and cancelled in different sources: the cancellation prevails.");
        }

        if ($result->uncertain > 0) {
            $this->warn("{$result->uncertain} old request(s) have no known final state: they were kept, but may have been executed or cancelled and purged. Replay will process them.");
        }

        if ($result->changedAnything()) {
            $this->warn('Importing does not erase anything. Run "php artisan erasure:replay" to apply the recovered requests to the restored data.');
        }

        if ($result->hasErrors()) {
            $this->error('The import finished with errors (identity conflicts, invalid lines or failed operations).');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
