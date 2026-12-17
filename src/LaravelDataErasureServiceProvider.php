<?php

declare(strict_types=1);

namespace Lenorix\LaravelDataErasure;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Lenorix\LaravelDataErasure\Commands\ExportCommand;
use Lenorix\LaravelDataErasure\Commands\ImportCommand;
use Lenorix\LaravelDataErasure\Commands\ProcessCommand;
use Lenorix\LaravelDataErasure\Commands\PruneCommand;
use Lenorix\LaravelDataErasure\Commands\ReplayCommand;
use Lenorix\LaravelDataErasure\Commands\UnlockImportCommand;
use Lenorix\LaravelDataErasure\Events\ErasureJournalFailed;
use Lenorix\LaravelDataErasure\Events\ErasurePersistenceFailed;
use Lenorix\LaravelDataErasure\Execution\Executor;
use Lenorix\LaravelDataErasure\Execution\Strategies\CustomStrategy;
use Lenorix\LaravelDataErasure\Execution\Strategies\DeleteStrategy;
use Lenorix\LaravelDataErasure\Execution\Strategies\RedactStrategy;
use Lenorix\LaravelDataErasure\Execution\StrategyResolver;
use Lenorix\LaravelDataErasure\Journal\Compactor;
use Lenorix\LaravelDataErasure\Journal\Journal;
use Lenorix\LaravelDataErasure\Recovery\Exporter;
use Lenorix\LaravelDataErasure\Recovery\Importer;
use Lenorix\LaravelDataErasure\Recovery\Reconciler;
use Lenorix\LaravelDataErasure\Recovery\Repairer;
use Lenorix\LaravelDataErasure\Registration\Canceller;
use Lenorix\LaravelDataErasure\Registration\Registrar;
use Lenorix\LaravelDataErasure\Retention\Pruner;
use Lenorix\LaravelDataErasure\Support\ImportLock;
use Lenorix\LaravelDataErasure\Support\RequestLock;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class LaravelDataErasureServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('laravel-data-erasure')
            ->hasConfigFile()
            ->hasCommands([ProcessCommand::class, ReplayCommand::class, ImportCommand::class, ExportCommand::class, PruneCommand::class, UnlockImportCommand::class])
            ->hasMigration('create_erasure_requests_table');
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(ErasureConfig::class);
        $this->app->bind(Journal::class);
        $this->app->singleton(Registrar::class);
        $this->app->singleton(Canceller::class);
        $this->app->bind(Importer::class);
        $this->app->singleton(Executor::class);
        $this->app->singleton(StrategyResolver::class, fn (Application $app) => new StrategyResolver($app, [
            'custom' => CustomStrategy::class,
            'delete' => DeleteStrategy::class,
            'redact' => RedactStrategy::class,
        ]));
        $this->app->bind(Exporter::class);
        $this->app->bind(Compactor::class, fn (Application $app) => new Compactor($app->make(Reconciler::class)));
        $this->app->bind(Pruner::class);
        $this->app->singleton(Reconciler::class);
        $this->app->singleton(RequestLock::class, fn (Application $app) => new RequestLock($app->make(CacheFactory::class), RequestLock::SECONDS_TO_WAIT, $app->make(ErasureConfig::class)->executionLockSeconds()));
        $this->app->singleton(Repairer::class);
        $this->app->singleton(ImportLock::class, fn (Application $app) => new ImportLock($app->make(CacheFactory::class)));
        $this->app->singleton(LaravelDataErasure::class);
    }

    public function packageBooted(): void
    {
        // A write left degraded asks for a repair pass at the next turn of erasure:process.
        $this->app->make('events')->listen([ErasureJournalFailed::class, ErasurePersistenceFailed::class], function (): void {
            $this->app->make(Repairer::class)->markNeeded();
        });
    }
}
