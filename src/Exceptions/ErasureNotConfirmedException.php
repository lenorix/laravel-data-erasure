<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Exceptions;

final class ErasureNotConfirmedException extends ErasureException
{
    public static function forRequest(string $id): self
    {
        return new self("No listener confirmed the erasure request [{$id}]; it stays pending.");
    }
}
