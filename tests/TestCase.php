<?php

namespace TamirRental\DocumentExtraction\Tests;

use Illuminate\Foundation\Application;
use Orchestra\Testbench\TestCase as Orchestra;
use TamirRental\DocumentExtraction\DocumentExtractionServiceProvider;

class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [
            DocumentExtractionServiceProvider::class,
        ];
    }

    /** @param  Application  $app */
    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        $app['config']->set('document-extraction.providers.koncile_ai.url', 'https://api.koncile.ai');
        $app['config']->set('document-extraction.providers.koncile_ai.key', 'test-api-key');
    }

    protected function defineDatabaseMigrations(): void
    {
        $migrations = [
            include __DIR__.'/../database/migrations/create_document_extractions_table.php.stub',
            include __DIR__.'/../database/migrations/add_retry_tracking_to_document_extractions_table.php.stub',
        ];

        foreach ($migrations as $migration) {
            $migration->up();
        }

        $this->beforeApplicationDestroyed(function () use ($migrations): void {
            foreach (array_reverse($migrations) as $migration) {
                $migration->down();
            }
        });
    }
}
