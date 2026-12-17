<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Execution\Strategies;

use Lenorix\LaravelDataErasure\Enums\ErasureExecutionMode;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Exceptions\UnsupportedStrategyException;

/**
 * Sets the registered columns to their non-personal replacement values.
 * Repeating it is harmless and a missing row is a success.
 */
final readonly class RedactStrategy extends QueryStrategy
{
    public function execute(ErasureRecord $record, ErasureExecutionMode $mode): void
    {
        $columns = $record->payload['columns'] ?? [];

        if (! is_array($columns) || $columns === []) {
            throw new UnsupportedStrategyException('A redact request has no columns.');
        }

        $values = [];

        foreach ($columns as $column => $value) {
            $values[(string) $column] = $value;
        }

        $this->query($record)->update($values);
    }
}
