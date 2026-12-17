<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Support;

use Closure;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Lenorix\LaravelDataErasure\Exceptions\ConcurrencyException;

/**
 * Serializes work on one request (cancel, execute, import) using Laravel's
 * cache locks. The cache driver must share locks between every process and
 * server running the package (database, redis or memcached).
 */
final readonly class RequestLock
{
    public const SECONDS_TO_HOLD = 120;

    public const SECONDS_TO_WAIT = 15;

    public function __construct(
        private CacheFactory $cache,
        private int $secondsToWait = self::SECONDS_TO_WAIT,
        private int $secondsToHold = self::SECONDS_TO_HOLD,
    ) {}

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     *
     * @throws ConcurrencyException
     */
    public function run(string $id, Closure $callback): mixed
    {
        $store = $this->cache->store()->getStore();

        if (! $store instanceof LockProvider) {
            throw new ConcurrencyException('The cache driver does not support locks. Use database, redis or memcached.');
        }

        $lock = $store->lock('laravel-data-erasure:request:'.strtolower($id), $this->secondsToHold);

        try {
            return $lock->block($this->secondsToWait, $callback);
        } catch (LockTimeoutException) {
            throw new ConcurrencyException("Another process is working on the erasure request [{$id}].");
        }
    }
}
