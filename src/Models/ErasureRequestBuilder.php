<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Models;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Lenorix\LaravelDataErasure\Exceptions\CannotRestoreCancelledRequest;
use Lenorix\LaravelDataErasure\Exceptions\ForbiddenOperationException;
use Lenorix\LaravelDataErasure\Exceptions\ImmutableFieldException;

/**
 * Protects the lifecycle rules of erasure requests against mass operations,
 * which skip model events.
 *
 * @extends Builder<ErasureRequest>
 */
final class ErasureRequestBuilder extends Builder
{
    private bool $modelSave = false;

    /**
     * Marks THIS builder as the one a model's own save() uses (model-level guards
     * already validated it). Other builders, such as those of observers, stay guarded.
     *
     * @internal
     */
    public function allowModelSave(): self
    {
        $this->modelSave = true;

        return $this;
    }

    /**
     * Mass cancellation is not supported: every cancellation must be journaled.
     */
    public function delete()
    {
        throw ForbiddenOperationException::make('Mass delete', 'Cancel requests one by one with LaravelDataErasure::cancel().');
    }

    /**
     * Physical removal is reserved for the retention policy.
     */
    public function forceDelete()
    {
        if (! ErasureRequest::inPackageOperation()) {
            throw ForbiddenOperationException::make('Force delete', 'Only the retention policy (erasure:prune) may remove requests physically.');
        }

        return parent::forceDelete();
    }

    public function update(array $values)
    {
        if (ErasureRequest::inPackageOperation() || $this->modelSave) {
            return parent::update($values);
        }

        foreach (array_keys($values) as $column) {
            $root = explode('->', (string) $column)[0];

            if (in_array($root, ErasureRequest::IMMUTABLE_FIELDS, true)) {
                throw ImmutableFieldException::forField($root);
            }
        }

        if (array_key_exists('deleted_at', $values)) {
            $value = $values['deleted_at'];

            if ($value === null || $value instanceof Expression) {
                throw CannotRestoreCancelledRequest::make();
            }
        }

        throw ForbiddenOperationException::make('Mass update', 'Change requests through their model, cancel() or the package commands, so every change reaches the journal.');
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        throw ForbiddenOperationException::make('Upsert', 'Requests are written by the package only.');
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        throw ForbiddenOperationException::make('Increment', 'Requests have no counters.');
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    public function insertOrIgnore(array $values): never
    {
        throw ForbiddenOperationException::make('insertOrIgnore', 'Requests are written by the package only.');
    }

    public function truncate(): never
    {
        throw ForbiddenOperationException::make('Truncate', 'Requests are only removed by the retention policy.');
    }

    /**
     * @param  array<array-key, mixed>  $attributes
     * @param  array<array-key, mixed>  $values
     */
    public function updateOrInsert(array $attributes, $values = []): never
    {
        throw ForbiddenOperationException::make('updateOrInsert', 'Requests are written by the package only.');
    }

    /**
     * @param  string|null  $column
     */
    public function touch($column = null)
    {
        if (ErasureRequest::inPackageOperation()) {
            return parent::touch($column);
        }

        throw ForbiddenOperationException::make('Touch', 'Requests have no touch semantics.');
    }

    public function incrementEach(array $columns, array $extra = [])
    {
        throw ForbiddenOperationException::make('Increment', 'Requests have no counters.');
    }

    public function decrementEach(array $columns, array $extra = [])
    {
        throw ForbiddenOperationException::make('Decrement', 'Requests have no counters.');
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        throw ForbiddenOperationException::make('Decrement', 'Requests have no counters.');
    }
}
