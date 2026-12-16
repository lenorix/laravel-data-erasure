<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Enums;

enum ConflictType: string
{
    /** Two representations of the same id disagree on identity fields. This is an error. */
    case Identity = 'identity';

    /** Sources report the same request as executed and as cancelled. Cancellation wins; this is a warning. */
    case ExecutedAndCancelled = 'executed_and_cancelled';
}
