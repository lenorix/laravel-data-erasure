<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Enums;

enum ErasureStrategy: string
{
    /** Physical removal of the record. */
    case Delete = 'delete';

    /** Replaces columns or fields with non-personal values. */
    case Redact = 'redact';

    /** Delegates the erasure to the application through events. */
    case Custom = 'custom';
}
