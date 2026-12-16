<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Events;

use Lenorix\LaravelDataErasure\ErasureRecord;

final readonly class ErasureImported
{
    /**
     * @param  bool  $created  true when the request did not exist in the database, false when it was merged.
     */
    public function __construct(public ErasureRecord $record, public bool $created, public string $source) {}
}
