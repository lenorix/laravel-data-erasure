<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Support;

use Closure;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Lenorix\LaravelDataErasure\Exceptions\ConcurrencyException;

/**
 * Held while an import reconciles the table with the journals.
 *
 * An import changes requests one by one, so for a moment a batch can be
 * half cancelled. While the lock is held, execution (scheduled processing,
 * replay and explicit execution) and pruning do nothing and simply run on
 * their next turn. Two imports cannot run at the same time either.
 *
 * The lock expires by itself after SECONDS_TO_HOLD, so an import killed
 * halfway does not pause the package for ever.
 */
final readonly class ImportLock
{
    public const KEY = 'laravel-data-erasure:import';

    public const SECONDS_TO_HOLD = 7200;

    public function __construct(private CacheFactory $cache) {}

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     *
     * @throws ConcurrencyException when another import is running.
     */
    public function run(Closure $callback): mixed
    {
        $lock = $this->lock();

        if (! $lock->get()) {
            throw new ConcurrencyException('Another import is running. Wait for it to finish.');
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    /**
     * True while an import is running.
     */
    public function held(): bool
    {
        $lock = $this->lock();

        if ($lock->get()) {
            $lock->release();

            return false;
        }

        return true;
    }

    /**
     * Releases the lock whoever holds it: for an import that was killed.
     */
    public function forceRelease(): void
    {
        $this->lock()->forceRelease();
    }

    private function lock(): Lock
    {
        $store = $this->cache->store()->getStore();

        if (! $store instanceof LockProvider) {
            throw new ConcurrencyException('The cache driver does not support locks. Use database, redis or memcached.');
        }

        return $store->lock(self::KEY, self::SECONDS_TO_HOLD);
    }
}
