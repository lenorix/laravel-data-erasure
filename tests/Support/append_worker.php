<?php

declare(strict_types=1);

// Appends N long lines to a journal. Used to test concurrent writers across processes.
// Usage: php append_worker.php <journal> <worker-id> <count>

require __DIR__.'/../../vendor/autoload.php';

use Lenorix\LaravelDataErasure\Journal\JournalFile;

[, $path, $worker, $count] = $argv;

$journal = new JournalFile($path, fsync: false);

for ($i = 0; $i < (int) $count; $i++) {
    $journal->append(json_encode(['worker' => (int) $worker, 'n' => $i, 'pad' => str_repeat('x', 6000)], JSON_THROW_ON_ERROR));
}
