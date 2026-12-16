<?php

declare(strict_types=1);

use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Journal\Journal;
use Lenorix\LaravelDataErasure\Tests\Support\RandomRecords;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/erasure-multi-'.bin2hex(random_bytes(6));
    $this->a = $this->dir.'/a/log.jsonl';
    $this->b = $this->dir.'/b/log.jsonl';
    config()->set('data-erasure.journal.paths', [$this->a, $this->b]);
    config()->set('data-erasure.journal.fsync', false);
});

afterEach(function () {
    if (is_dir($this->dir)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }

        @rmdir($this->dir);
    }
});

it('writes the same line to every destination', function () {
    $record = (new RandomRecords(21))->record();

    $result = app(Journal::class)->append($record);

    expect($result->succeeded())->toBeTrue()
        ->and($result->complete())->toBeTrue()
        ->and($result->destinations)->toBe(2)
        ->and(file_get_contents($this->a))->toBe($record->toJsonLine()."\n")
        ->and(file_get_contents($this->b))->toBe($record->toJsonLine()."\n")
        ->and(ErasureRecord::fromJsonLine(trim(file_get_contents($this->a)))->equals($record))->toBeTrue();
});

it('keeps writing to the other destinations when one fails and reports it', function () {
    mkdir($this->dir.'/a', 0775, true);
    mkdir($this->a); // a directory where the journal file should be

    $record = (new RandomRecords(22))->record();
    $result = app(Journal::class)->append($record);

    expect($result->succeeded())->toBeTrue()
        ->and($result->complete())->toBeFalse()
        ->and(array_keys($result->failures))->toBe([$this->a])
        ->and(file_get_contents($this->b))->toBe($record->toJsonLine()."\n");
})->group('INV-010', 'INV-057');

it('fails only when every destination fails', function () {
    mkdir($this->dir.'/a', 0775, true);
    mkdir($this->dir.'/b', 0775, true);
    mkdir($this->a);
    mkdir($this->b);

    $result = app(Journal::class)->append((new RandomRecords(23))->record());

    expect($result->succeeded())->toBeFalse()->and($result->failures)->toHaveCount(2);
})->group('INV-015');

it('does nothing when the journal is disabled', function () {
    config()->set('data-erasure.journal.enabled', false);

    $result = app(Journal::class)->append((new RandomRecords(24))->record());

    expect($result->enabled)->toBeFalse()
        ->and($result->succeeded())->toBeTrue()
        ->and(file_exists($this->a))->toBeFalse()
        ->and(app(Journal::class)->destinations())->toBe([]);
});

it('reports an invalid configuration as a failure instead of throwing', function () {
    config()->set('data-erasure.journal.paths', [42]);

    $result = app(Journal::class)->append((new RandomRecords(25))->record());

    expect($result->succeeded())->toBeFalse();
});

it('does not store the original values of the data to erase', function () {
    $record = (new RandomRecords(26))->record();
    app(Journal::class)->append($record);

    $decoded = json_decode(trim(file_get_contents($this->a)), true);

    expect(array_keys($decoded))->toBe([
        'version', 'id', 'connection', 'container', 'model', 'record_id', 'strategy', 'payload',
        'effective_at', 'executed_at', 'created_at', 'updated_at', 'deleted_at',
    ]);
})->group('INV-016');
