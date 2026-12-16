<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Journal\JournalFile;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;

/**
 * Writes records as a JSONL source and returns its path.
 *
 * @param  list<ErasureRecord>  $records
 */
function writeSource(string $path, array $records): string
{
    $file = new JournalFile($path, false);

    foreach ($records as $record) {
        $file->append($record->toJsonLine());
    }

    return $path;
}

/**
 * The whole request table as comparable arrays, ordered by id.
 *
 * @return list<array<string, mixed>>
 */
function dbState(): array
{
    return ErasureRequest::withTrashed()->orderBy('id')->get()
        ->map(fn (ErasureRequest $request): array => ErasureRecord::fromModel($request)->toArray())
        ->all();
}

function at(string $date): CarbonImmutable
{
    return CarbonImmutable::parse($date, 'UTC');
}

/**
 * Same request, different state.
 */
function withState(ErasureRecord $record, ?string $executed = null, ?string $deleted = null, ?string $created = null, ?string $updated = null): ErasureRecord
{
    return $record->withState(
        $executed ? at($executed) : null,
        $deleted ? at($deleted) : null,
        $created ? at($created) : $record->createdAt,
        $updated ? at($updated) : $record->updatedAt,
    );
}

function lineCount(string $path): int
{
    return is_file($path) ? count(array_filter(file($path, FILE_IGNORE_NEW_LINES), fn (string $l) => $l !== '')) : 0;
}
