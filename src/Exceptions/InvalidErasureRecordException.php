<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Exceptions;

final class InvalidErasureRecordException extends ErasureException
{
    public static function because(string $reason): self
    {
        return new self($reason);
    }
}
