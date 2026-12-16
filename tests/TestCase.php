<?php

namespace Lenorix\LaravelDataErasure\Tests;

use Illuminate\Database\Eloquent\Factories\Factory;
use Lenorix\LaravelDataErasure\LaravelDataErasureServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        Factory::guessFactoryNamesUsing(
            fn (string $modelName) => 'Lenorix\\LaravelDataErasure\\Database\\Factories\\'.class_basename($modelName).'Factory'
        );
    }

    protected function getPackageProviders($app)
    {
        return [
            LaravelDataErasureServiceProvider::class,
        ];
    }

    public function getEnvironmentSetUp($app)
    {
        config()->set('database.default', 'testing');

    }

    protected function defineDatabaseMigrations(): void
    {
        $this->runPackageMigration();
    }

    protected function runPackageMigration(): void
    {
        (include __DIR__.'/../database/migrations/create_erasure_requests_table.php.stub')->up();
    }
}
