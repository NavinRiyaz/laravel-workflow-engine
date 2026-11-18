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
}
