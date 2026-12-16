<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Exceptions;

final class ForbiddenOperationException extends ErasureException
{
    public static function make(string $operation, string $hint): self
    {
        return new self("{$operation} is not allowed on erasure requests. {$hint}");
    }
}
