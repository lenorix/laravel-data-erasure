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
final class ImportLock
{
    public const KEY = 'laravel-data-erasure:import';

    /** Set while an import runs. Asking whether one is running reads it and never takes the lock. */
    public const MARKER = 'laravel-data-erasure:import:running';

    public const SECONDS_TO_HOLD = 7200;

    private ?Lock $current = null;

    public function __construct(private readonly CacheFactory $cache) {}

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

        $this->cache->store()->put(self::MARKER, true, self::SECONDS_TO_HOLD);
        $this->current = $lock;

        try {
            return $callback();
        } finally {
            $this->current = null;
            $this->cache->store()->forget(self::MARKER);
            $lock->release();
        }
    }

    /**
     * Extends the hold of a running import: a long one must not outlive the lock.
     * Called as the import makes progress; it does nothing outside one.
     */
    public function renew(): void
    {
        if ($this->current === null) {
            return;
        }

        $this->cache->store()->put(self::MARKER, true, self::SECONDS_TO_HOLD);

        try {
            if ($this->current instanceof \Illuminate\Cache\Lock) {
                $this->current->refresh(self::SECONDS_TO_HOLD);
            }
        } catch (\Throwable) {
            // A driver that cannot refresh keeps the original hold.
        }
    }

    /**
     * True while an import is running. It only reads a marker: it never takes the lock,
     * so asking cannot make an import that is starting fail, and it needs no lock support.
     * The answer changes while other processes run, so repeated calls can differ.
     *
     * @phpstan-impure
     */
    public function held(): bool
    {
        return $this->cache->store()->has(self::MARKER);
    }

    /**
     * Releases the lock whoever holds it: for an import that was killed.
     */
    public function forceRelease(): void
    {
        $this->cache->store()->forget(self::MARKER);

        try {
            $this->lock()->forceRelease();
        } catch (ConcurrencyException) {
            // The cache has no locks: there is only the marker.
        }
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
