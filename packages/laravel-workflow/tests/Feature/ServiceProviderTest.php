<?php

declare(strict_types=1);

use Illuminate\Support\ServiceProvider;
use NavinPrakash\LaravelWorkflow\Application\Contracts\IdentifierGenerator;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Infrastructure\Identifiers\SymfonyUuidV7Generator;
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

it('resolves the UUIDv7 generator through the Laravel container', function (): void {
    $generator = $this->app->make(IdentifierGenerator::class);

    expect($generator)
        ->toBeInstanceOf(SymfonyUuidV7Generator::class)
        ->and($generator->generate())
        ->toBeInstanceOf(PublicId::class);
});

it('registers the identifier generator as a singleton', function (): void {
    $first = $this->app->make(IdentifierGenerator::class);
    $second = $this->app->make(IdentifierGenerator::class);

    expect($first)->toBe($second);
});
