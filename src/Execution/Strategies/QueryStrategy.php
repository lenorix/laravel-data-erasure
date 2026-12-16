<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Execution\Strategies;

use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Exceptions\UnsupportedStrategyException;

/**
 * Base of the generic strategies: they use the Query Builder only, with the
 * identifiers already validated and the values always bound, and only on
 * engines known to be compatible.
 */
abstract readonly class QueryStrategy implements Strategy
{
    public const SUPPORTED_DRIVERS = ['mysql', 'mariadb', 'pgsql', 'sqlite', 'sqlsrv'];

    public function __construct(private ConnectionResolverInterface $connections) {}

    protected function query(ErasureRecord $record): Builder
    {
        $connection = $this->connections->connection($record->connection);

        if (! method_exists($connection, 'getDriverName') || ! in_array($connection->getDriverName(), self::SUPPORTED_DRIVERS, true)) {
            throw new UnsupportedStrategyException("The strategy [{$record->strategy->value}] is not supported by the connection [{$record->connection}]. Use a custom strategy.");
        }

        return $connection->table($record->container)->where($this->key($record), $record->recordId);
    }

    protected function key(ErasureRecord $record): string
    {
        $key = $record->payload['key'] ?? 'id';

        return is_string($key) ? $key : 'id';
    }
}
