<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure\Tests\Support;

use Lenorix\LaravelDataErasure\Enums\ErasureExecutionMode;
use Lenorix\LaravelDataErasure\ErasureRecord;
use Lenorix\LaravelDataErasure\Execution\Strategies\Strategy;

final class FakeStrategy implements Strategy
{
    /** @var list<array{string, ErasureExecutionMode}> */
    public static array $calls = [];

    /** @var array<string, true> ids that must fail */
    public static array $failing = [];

    public static ?\Closure $onExecute = null;

    public static function reset(): void
    {
        self::$calls = [];
        self::$failing = [];
        self::$onExecute = null;
    }

    public function execute(ErasureRecord $record, ErasureExecutionMode $mode): void
    {
        self::$calls[] = [$record->id, $mode];

        if (self::$onExecute !== null) {
            (self::$onExecute)($record, $mode);
        }

        if (isset(self::$failing[$record->id])) {
            throw new \RuntimeException('strategy failed');
        }
    }
}
