<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Execution\Strategies;

use Lenorix\LaravelDataErasure\Enums\ErasureExecutionMode;
use Lenorix\LaravelDataErasure\ErasureRecord;

/**
 * Physically deletes the row with the Query Builder. It never turns into a
 * soft delete, fires no model events and cascades only what the database does.
 * Deleting a row that is already gone is a success.
 */
final readonly class DeleteStrategy extends QueryStrategy
{
    public function execute(ErasureRecord $record, ErasureExecutionMode $mode): void
    {
        $this->query($record)->delete();
    }
}
