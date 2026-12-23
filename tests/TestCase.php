<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Tests;

use NavinPrakash\LaravelWorkflow\LaravelWorkflowServiceProvider;
use Orchestra\Testbench\TestCase as OrchestraTestCase;

abstract class TestCase extends OrchestraTestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            LaravelWorkflowServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        // The web middleware group used by the API routes encrypts cookies.
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));

        $connection = getenv('WORKFLOW_TEST_DB_CONNECTION') ?: 'sqlite';

        if ($connection === 'sqlite') {
            $app['config']->set('database.default', 'sqlite');

            $app['config']->set('database.connections.sqlite', [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ]);

            return;
        }

        if ($connection === 'pgsql') {
            $app['config']->set('database.default', 'pgsql');

            $app['config']->set('database.connections.pgsql', [
                'driver' => 'pgsql',
                'host' => getenv('WORKFLOW_TEST_DB_HOST') ?: '127.0.0.1',
                'port' => getenv('WORKFLOW_TEST_DB_PORT') ?: '5432',
                'database' => getenv('WORKFLOW_TEST_DB_DATABASE') ?: 'workflow_engine_test',
                'username' => getenv('WORKFLOW_TEST_DB_USERNAME') ?: 'workflow_engine_test',
                'password' => getenv('WORKFLOW_TEST_DB_PASSWORD') ?: '',
                'charset' => 'utf8',
                'prefix' => '',
                // migrate:fresh only wipes schemas on the search path (ADR-087).
                'search_path' => trim('public,'.(getenv('WORKFLOW_DB_SCHEMA') ?: ''), ','),
                'sslmode' => 'prefer',
            ]);

            return;
        }

        if ($connection === 'mysql') {
            $app['config']->set('database.default', 'mysql');

            $app['config']->set('database.connections.mysql', [
                'driver' => 'mysql',
                'host' => getenv('WORKFLOW_TEST_DB_HOST') ?: '127.0.0.1',
                'port' => getenv('WORKFLOW_TEST_DB_PORT') ?: '3306',
                'database' => getenv('WORKFLOW_TEST_DB_DATABASE') ?: 'workflow_engine_test',
                'username' => getenv('WORKFLOW_TEST_DB_USERNAME') ?: 'workflow_engine_test',
                'password' => getenv('WORKFLOW_TEST_DB_PASSWORD') ?: '',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '',
                'strict' => true,
                'engine' => 'InnoDB',
            ]);

            return;
        }

        throw new \InvalidArgumentException(
            sprintf('Unsupported workflow test database connection: %s', $connection),
        );
    }
}
