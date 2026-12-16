<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Models;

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
        if (! ErasureRequest::inPackageOperation()) {
            foreach (ErasureRequest::IMMUTABLE_FIELDS as $field) {
                if (array_key_exists($field, $values)) {
                    throw ImmutableFieldException::forField($field);
                }
            }

            if (array_key_exists('deleted_at', $values) && $values['deleted_at'] === null) {
                throw CannotRestoreCancelledRequest::make();
            }
        }

        return parent::update($values);
    }
}
