<?php

namespace Lenorix\LaravelDataErasure;

use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Lenorix\LaravelDataErasure\Commands\LaravelDataErasureCommand;

class LaravelDataErasureServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        /*
         * This class is a Package Service Provider
         *
         * More info: https://github.com/spatie/laravel-package-tools
         */
        $package
            ->name('laravel-data-erasure')
            ->hasConfigFile()
            ->hasViews()
            ->hasMigration('create_laravel_data_erasure_table')
            ->hasCommand(LaravelDataErasureCommand::class);
    }
}
