<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Registration;

/**
 * What happened when a batch was written: one result per request, in order.
 */
final readonly class BatchResult
{
    /**
     * @param  list<PersistenceResult>  $results
     */
    public function __construct(public string $id, public array $results) {}

    /**
     * @return list<string> ULIDs of the requests, in execution order.
     */
    public function requestIds(): array
    {
        return array_map(static fn (PersistenceResult $result): string => $result->record->id, $this->results);
    }

    public function degraded(): bool
    {
        foreach ($this->results as $result) {
            if ($result->degraded()) {
                return true;
            }
        }

        return false;
    }
}
