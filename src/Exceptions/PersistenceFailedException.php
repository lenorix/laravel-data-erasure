<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Exceptions;

use Lenorix\LaravelDataErasure\Registration\PersistenceResult;

final class PersistenceFailedException extends ErasureException
{
    public function __construct(public readonly PersistenceResult $result)
    {
        parent::__construct('The erasure request could not be persisted in the database nor in the journal.');
    }
}
