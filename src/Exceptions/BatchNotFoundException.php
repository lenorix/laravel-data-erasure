<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Exceptions;

final class BatchNotFoundException extends ErasureException
{
    public static function forId(string $id): self
    {
        return new self("The erasure batch [{$id}] does not exist.");
    }
}
