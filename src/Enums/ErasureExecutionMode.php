<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Enums;

enum ErasureExecutionMode: string
{
    /** Executes pending requests. */
    case Normal = 'normal';

    /** Reapplies requests after restoring data from a backup. */
    case Replay = 'replay';
}
