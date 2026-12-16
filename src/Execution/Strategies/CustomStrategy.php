<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Execution\Strategies;

use Illuminate\Contracts\Events\Dispatcher;
use Lenorix\LaravelDataErasure\Enums\ErasureExecutionMode;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Events\ErasureRequested;
use Lenorix\LaravelDataErasure\Exceptions\ErasureNotConfirmedException;

/**
 * Delegates the erasure to the application through ErasureRequested.
 *
 * The request counts as executed only if at least one listener confirmed it and
 * none threw (an exception propagates and keeps the request pending). Listeners
 * run synchronously so their completion and errors can be observed.
 */
final readonly class CustomStrategy implements Strategy
{
    public function __construct(private Dispatcher $events) {}

    public function execute(ErasureRecord $record, ErasureExecutionMode $mode): void
    {
        $event = new ErasureRequested($record, $mode);

        $this->events->dispatch($event);

        if (! $event->isConfirmed()) {
            throw ErasureNotConfirmedException::forRequest($record->id);
        }
    }
}
