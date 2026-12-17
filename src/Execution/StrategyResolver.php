<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Execution;

use Illuminate\Contracts\Container\Container;
use Lenorix\LaravelDataErasure\Enums\ErasureStrategy;
use Lenorix\LaravelDataErasure\Exceptions\UnsupportedStrategyException;
use Lenorix\LaravelDataErasure\Execution\Strategies\Strategy;

/**
 * Maps the strategy of a request to the code that applies it.
 */
final readonly class StrategyResolver
{
    /**
     * @param  array<string, class-string<Strategy>>  $map  strategy value => class
     */
    public function __construct(private Container $container, private array $map = []) {}

    public function for(ErasureStrategy $strategy): Strategy
    {
        $class = $this->map[$strategy->value] ?? null;

        if ($class === null) {
            throw new UnsupportedStrategyException("The strategy [{$strategy->value}] is not available.");
        }

        $instance = $this->container->make($class);

        if (! $instance instanceof Strategy) {
            throw new UnsupportedStrategyException("The strategy [{$strategy->value}] is not a strategy.");
        }

        return $instance;
    }
}
