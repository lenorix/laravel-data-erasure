<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Exceptions;

final class ImmutableFieldException extends ErasureException
{
    public static function forField(string $field): self
    {
        return new self("The field [{$field}] of an erasure request cannot be changed once it is registered. Cancel the request and register a new one.");
    }
}
