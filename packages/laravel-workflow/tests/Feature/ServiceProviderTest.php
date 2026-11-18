<?php

declare(strict_types=1);

use Illuminate\Support\ServiceProvider;
use NavinPrakash\LaravelWorkflow\LaravelWorkflowServiceProvider;

it('registers the workflow service provider with the Laravel application', function (): void {
    $providers = $this->app->getLoadedProviders();

    expect($providers)
        ->toHaveKey(LaravelWorkflowServiceProvider::class);
});

it('uses Laravel service provider as its base class', function (): void {
    expect(is_subclass_of(
        LaravelWorkflowServiceProvider::class,
        ServiceProvider::class,
    ))->toBeTrue();
});
