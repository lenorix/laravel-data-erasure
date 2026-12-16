<?php

declare(strict_types=1);

use Lenorix\LaravelDataErasure\Journal\JournalFile;
use Lenorix\LaravelDataErasure\Journal\JournalReader;
use Lenorix\LaravelDataErasure\Tests\Support\RandomRecords;

beforeEach(function () {
    $this->path = sys_get_temp_dir().'/erasure-reader-'.bin2hex(random_bytes(6)).'.jsonl';
});

afterEach(function () {
    @unlink($this->path);
    @unlink($this->path.'.lock');
});

it('reads nothing from a missing file', function () {
    $reader = new JournalReader($this->path);

    expect($reader->exists())->toBeFalse()
        ->and(iterator_to_array($reader->lines()))->toBe([])
        ->and($reader->snapshotSize())->toBe(0);
});

it('reads every valid record in order', function () {
    $gen = new RandomRecords(11);
    $records = [$gen->record(), $gen->record(), $gen->record()];
    $journal = new JournalFile($this->path, false);

    foreach ($records as $record) {
        $journal->append($record->toJsonLine());
    }

    $lines = iterator_to_array((new JournalReader($this->path))->lines(), false);

    expect($lines)->toHaveCount(3);

    foreach ($lines as $i => $line) {
        expect($line->isValid())->toBeTrue()
            ->and($line->record->equals($records[$i]))->toBeTrue()
            ->and($line->number)->toBe($i + 1);
    }
})->group('INV-069');

it('skips a damaged line and keeps reading', function () {
    $good = (new RandomRecords(12))->record();
    file_put_contents($this->path, $good->toJsonLine()."\n{\"version\":1,\"id\":\n\nnot json at all\n".$good->toJsonLine()."\n");

    $lines = iterator_to_array((new JournalReader($this->path))->lines(), false);

    expect($lines)->toHaveCount(4)
        ->and(array_map(fn ($l) => $l->isValid(), $lines))->toBe([true, false, false, true])
        ->and($lines[1]->error)->not->toBeEmpty()
        ->and($lines[1]->number)->toBe(2)
        ->and($lines[2]->number)->toBe(4);
})->group('INV-013');

it('accepts a last record without the trailing newline', function () {
    $record = (new RandomRecords(13))->record();
    file_put_contents($this->path, $record->toJsonLine());

    $lines = iterator_to_array((new JournalReader($this->path))->lines(), false);

    expect($lines)->toHaveCount(1)->and($lines[0]->isValid())->toBeTrue();
});

it('reports a truncated last line as invalid', function () {
    $record = (new RandomRecords(14))->record();
    file_put_contents($this->path, $record->toJsonLine()."\n".substr($record->toJsonLine(), 0, 40));

    $lines = iterator_to_array((new JournalReader($this->path))->lines(), false);

    expect(array_map(fn ($l) => $l->isValid(), $lines))->toBe([true, false]);
})->group('INV-013', 'INV-061');

it('reports an oversized line as invalid without exhausting memory and recovers on the next line', function () {
    $record = (new RandomRecords(15))->record();
    file_put_contents($this->path, str_repeat('x', 50_000)."\n".$record->toJsonLine()."\n");

    $lines = iterator_to_array((new JournalReader($this->path, maxLineBytes: 10_000))->lines(), false);

    expect(array_map(fn ($l) => $l->isValid(), $lines))->toBe([false, true])
        ->and($lines[0]->error)->toContain('maximum size');
})->group('INV-066');

it('only reads what existed at the snapshot', function () {
    $gen = new RandomRecords(16);
    $journal = new JournalFile($this->path, false);
    $journal->append($gen->record()->toJsonLine());
    $journal->append($gen->record()->toJsonLine());

    $reader = new JournalReader($this->path);
    $size = $reader->snapshotSize();

    $journal->append($gen->record()->toJsonLine());

    expect(iterator_to_array($reader->lines($size), false))->toHaveCount(2)
        ->and(iterator_to_array($reader->lines(), false))->toHaveCount(3);
})->group('INV-056');

it('streams a large journal with bounded memory', function () {
    $record = (new RandomRecords(17))->record()->toJsonLine();
    $handle = fopen($this->path, 'wb');

    for ($i = 0; $i < 20_000; $i++) {
        fwrite($handle, $record."\n");
    }

    fclose($handle);

    gc_collect_cycles();
    $before = memory_get_usage();
    $count = 0;

    foreach ((new JournalReader($this->path))->lines() as $line) {
        $count++;
    }

    expect($count)->toBe(20_000)
        ->and(memory_get_usage() - $before)->toBeLessThan(5_000_000);
})->group('INV-066');
