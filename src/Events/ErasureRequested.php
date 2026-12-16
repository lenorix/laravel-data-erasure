<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Events;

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
 */
final class ErasureRequested
{
    private bool $confirmed = false;

    public function __construct(public readonly ErasureRecord $record) {}

    public function confirm(): void
    {
        $this->confirmed = true;
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed;
    }
}
