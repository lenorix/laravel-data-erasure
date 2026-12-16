<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Exceptions;

final class CannotRestoreCancelledRequest extends ErasureException
{
    public static function make(): self
    {
        return new self('A cancelled erasure request cannot be restored. Register a new request instead.');
    }
}
