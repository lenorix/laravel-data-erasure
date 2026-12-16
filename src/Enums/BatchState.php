<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Enums;

/**
 * Progress of a batch of erasure requests.
 */
enum BatchState: string
{
    /** No request of the batch has been executed. */
    case NotStarted = 'not_started';

    /** Some requests have been executed, not all. */
    case Partial = 'partial';

    /** Every request of the batch has been executed. */
    case Complete = 'complete';

    /** The batch was cancelled: none of its requests will be executed. */
    case Cancelled = 'cancelled';
}
