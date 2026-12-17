<?php

namespace Lenorix\LaravelDataErasure\Tests;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Lenorix\LaravelDataErasure\LaravelDataErasureServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    /** Isolated directory for the journal of each test. */
    protected string $journalDir;

    protected function setUp(): void
    {
        parent::setUp();

        Factory::guessFactoryNamesUsing(
            fn (string $modelName) => 'Lenorix\\LaravelDataErasure\\Database\\Factories\\'.class_basename($modelName).'Factory'
        );

        $this->journalDir = sys_get_temp_dir().'/erasure-test-'.bin2hex(random_bytes(6));
        config()->set('data-erasure.journal.path', $this->journalDir.'/erasure-log.jsonl');
        config()->set('data-erasure.journal.fsync', false);
        // Tests register requests and run them at once; the delay has its own tests.
        config()->set('data-erasure.defaults.effective_delay_days', 0);

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
        });
    }

    protected function tearDown(): void
    {
        if (is_dir($this->journalDir)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->journalDir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
                $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }

            @rmdir($this->journalDir);
        }

        parent::tearDown();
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

    /**
     * @return list<array<string, mixed>> decoded lines of the first journal destination
     */
    protected function journalLines(?string $path = null): array
    {
        $path ??= $this->journalDir.'/erasure-log.jsonl';

        if (! is_file($path)) {
            return [];
        }

        return array_map(
            fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
            array_values(array_filter(file($path, FILE_IGNORE_NEW_LINES), fn (string $l) => $l !== '')),
        );
    }
}
