<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Exceptions;

final class RequestNotFoundException extends ErasureException
{
    public static function forId(string $id): self
    {
        return new self("The erasure request [{$id}] does not exist.");
    }
}
