<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow;

use Illuminate\Support\ServiceProvider;
use NavinPrakash\LaravelWorkflow\Application\Contracts\IdentifierGenerator;
use NavinPrakash\LaravelWorkflow\Infrastructure\Identifiers\SymfonyUuidV7Generator;

final class LaravelWorkflowServiceProvider extends ServiceProvider
{
    /**
     * Register package services in the Laravel container
     */
    public function register(): void
    {
        $this->app->singleton(
            IdentifierGenerator::class,
            SymfonyUuidV7Generator::class,
        );
    }

    /**
     * Bootstrap package resources
     */
    public function boot(): void {}
}
