<?php

namespace DevWizard\Textify\Tests;

use DevWizard\Textify\TextifyServiceProvider;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;

class TestCase extends Orchestra
{
    /**
     * The latest test response (for testbench compatibility).
     */
    public static $latestResponse = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dropTestTables();

        Factory::guessFactoryNamesUsing(
            fn (string $modelName) => 'DevWizard\\Textify\\Database\\Factories\\'.class_basename($modelName).'Factory'
        );
    }

    protected function tearDown(): void
    {
        $this->dropTestTables();

        if (env('TEXTIFY_TEST_DB')) {
            DB::disconnect();
        }

        parent::tearDown();
    }

    private function dropTestTables(): void
    {
        if (! env('TEXTIFY_TEST_DB')) {
            return;
        }

        foreach (['textify_activities', 'cache', 'cache_locks'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    protected function getPackageProviders($app)
    {
        return [
            TextifyServiceProvider::class,
        ];
    }

    public function getEnvironmentSetUp($app)
    {
        $driver = env('TEXTIFY_TEST_DB') ?: 'testing';

        config()->set('database.default', $driver);

        if ($driver !== 'testing') {
            config()->set("database.connections.{$driver}.database", 'textify_test');
        }

        /*
         foreach (\Illuminate\Support\Facades\File::allFiles(__DIR__ . '/database/migrations') as $migration) {
            (include $migration->getRealPath())->up();
         }
         */
    }
}
