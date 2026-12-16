<?php

declare(strict_types=1);

// Appends N valid, distinct requests to a journal (concurrent writers vs compaction).
// Usage: php append_records_worker.php <journal> <worker-id> <count>

require __DIR__.'/../../vendor/autoload.php';

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Lenorix\LaravelDataErasure\Enums\ErasureStrategy;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Journal\JournalFile;

[, $path, $worker, $count] = $argv;

$journal = new JournalFile($path, fsync: false);
$now = CarbonImmutable::now('UTC');

for ($i = 0; $i < (int) $count; $i++) {
    $record = ErasureRecord::make(
        strtolower((string) Str::ulid()), 'testing', 'users', null, "w{$worker}-{$i}", ErasureStrategy::Custom, null,
        $now, null, $now, $now, null,
    );

    $journal->append($record->toJsonLine());
}
