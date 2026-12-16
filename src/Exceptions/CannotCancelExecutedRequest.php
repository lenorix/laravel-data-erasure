<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Exceptions;

final class CannotCancelExecutedRequest extends ErasureException
{
    public static function forRequest(string $id): self
    {
        return new self("The erasure request [{$id}] has already been executed and cannot be cancelled.");
    }
}
