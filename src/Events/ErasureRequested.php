<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Events;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Lenorix\LaravelDataErasure\Enums\ErasureExecutionMode;
use Lenorix\LaravelDataErasure\ErasureRecord;

/**
 * Asks the application to erase a record with the custom strategy.
 *
 * Contract: a listener that handles the request calls $event->confirm() once
 * the erasure is done. The request is marked as executed only when at least
 * one listener confirmed and none threw. Otherwise it stays pending and
 * ErasureFailed is emitted.
 *
 * A listener that does not handle the request must simply return. It must NOT
 * return false: Laravel stops calling the remaining listeners when one does,
 * and the request would never be confirmed.
 *
 * In replay mode the data may have been restored from a backup: the listener
 * must reapply the erasure even if it already did it before.
 */
final class ErasureRequested
{
    private bool $confirmed = false;

    public function __construct(
        public readonly ErasureRecord $record,
        public readonly ErasureExecutionMode $mode = ErasureExecutionMode::Normal,
    ) {}

    public function confirm(): void
    {
        $this->confirmed = true;
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed;
    }

    public function isReplay(): bool
    {
        return $this->mode === ErasureExecutionMode::Replay;
    }

    /**
     * Whether the request targets this Eloquent model (class name or morph alias).
     *
     * @param  class-string<Model>  $class
     */
    public function isModel(string $class): bool
    {
        return $this->record->model !== null
            && ($this->record->model === $class || $this->record->model === Relation::getMorphAlias($class));
    }
}
