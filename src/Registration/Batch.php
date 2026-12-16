<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Registration;

use Lenorix\LaravelDataErasure\Enums\BatchState;
use Lenorix\LaravelDataErasure\Exceptions\BatchNotFoundException;
use Lenorix\LaravelDataErasure\Exceptions\CannotCancelBatchException;
use Lenorix\LaravelDataErasure\Exceptions\PersistenceFailedException;
use Lenorix\LaravelDataErasure\Models\ErasureRequest;

/**
 * An existing batch of erasure requests: its progress and its cancellation.
 */
final readonly class Batch
{
    public function __construct(private string $id, private Canceller $canceller) {}

    public function id(): string
    {
        return $this->id;
    }

    /**
     * How many requests of the batch have been executed, of how many.
     *
     * @throws BatchNotFoundException
     */
    public function status(): BatchStatus
    {
        $id = strtolower($this->id);

        $rows = ErasureRequest::withTrashed()->where('group_id', $id)->get(['id', 'executed_at', 'deleted_at']);

        if ($rows->isEmpty()) {
            throw BatchNotFoundException::forId($id);
        }

        $total = $rows->count();
        $executed = $rows->filter(fn (ErasureRequest $row): bool => $row->executed_at !== null)->count();
        $cancelled = $rows->filter(fn (ErasureRequest $row): bool => $row->deleted_at !== null)->count();
        $pending = $rows->filter(fn (ErasureRequest $row): bool => $row->executed_at === null && $row->deleted_at === null)->count();

        $state = match (true) {
            $cancelled > 0 => BatchState::Cancelled,
            $executed === $total => BatchState::Complete,
            $executed === 0 => BatchState::NotStarted,
            default => BatchState::Partial,
        };

        return new BatchStatus($id, $state, $total, $executed, $pending, $cancelled);
    }

    /**
     * Cancels the whole batch, or none of it: it is refused once any request
     * was executed and from the safety margin before its effective date.
     *
     * @throws BatchNotFoundException
     * @throws CannotCancelBatchException
     * @throws PersistenceFailedException
     */
    public function cancel(): BatchResult
    {
        return $this->canceller->cancelBatch($this->id);
    }
}
