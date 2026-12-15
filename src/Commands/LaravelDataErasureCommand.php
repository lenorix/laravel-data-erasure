<?php

namespace Lenorix\LaravelDataErasure\Commands;

use Illuminate\Console\Command;

class LaravelDataErasureCommand extends Command
{
    public $signature = 'laravel-data-erasure';

    public $description = 'My command';

    public function handle(): int
    {
        $this->comment('All done');

        return self::SUCCESS;
    }
}
