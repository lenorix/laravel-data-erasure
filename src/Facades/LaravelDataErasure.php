<?php

namespace Lenorix\LaravelDataErasure\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @see \Lenorix\LaravelDataErasure\LaravelDataErasure
 */
class LaravelDataErasure extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return \Lenorix\LaravelDataErasure\LaravelDataErasure::class;
    }
}
