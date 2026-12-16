<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Registration;

use Illuminate\Database\Eloquent\Model;
use Lenorix\LaravelDataErasure\LaravelDataErasure;

/**
 * What the closure of BatchBuilder::add() receives: the same ways of choosing a
 * record as the facade, but the operations it returns belong to the batch.
 */
final readonly class BatchScope
{
    public function __construct(private LaravelDataErasure $erasure) {}

    public function model(Model $model): ErasureBuilder
    {
        return $this->erasure->model($model)->markAsBatched();
    }

    public function table(string $table): ErasureBuilder
    {
        return $this->erasure->table($table)->markAsBatched();
    }

    public function collection(string $collection): ErasureBuilder
    {
        return $this->erasure->collection($collection)->markAsBatched();
    }

    public function container(string $container): ErasureBuilder
    {
        return $this->erasure->container($container)->markAsBatched();
    }
}
