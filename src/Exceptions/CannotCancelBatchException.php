<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Exceptions;

use Carbon\CarbonImmutable;

final class CannotCancelBatchException extends ErasureException
{
    public static function executed(string $id): self
    {
        return new self("The erasure batch [{$id}] has already started to be executed and cannot be cancelled.");
    }

    public static function tooLate(string $id, CarbonImmutable $deadline): self
    {
        return new self("The erasure batch [{$id}] can no longer be cancelled: the limit was {$deadline->utc()->format('Y-m-d\\TH:i:s\\Z')}.");
    }
}
