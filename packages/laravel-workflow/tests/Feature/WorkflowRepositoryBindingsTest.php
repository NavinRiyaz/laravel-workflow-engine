<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Application\Contracts\ExecutionRepository;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowDefinitionRepository;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\Services\ActionHandlerRegistry;
use NavinPrakash\LaravelWorkflow\Infrastructure\Repositories\EloquentExecutionRepository;
use NavinPrakash\LaravelWorkflow\Infrastructure\Repositories\EloquentWorkflowDefinitionRepository;
use NavinPrakash\LaravelWorkflow\Infrastructure\Repositories\EloquentWorkflowVersionRepository;

it('resolves the workflow definition repository from the service container', function (): void {
    $repository = app(WorkflowDefinitionRepository::class);

    expect($repository)
        ->toBeInstanceOf(EloquentWorkflowDefinitionRepository::class);
});

it('resolves the workflow version repository from the service container', function (): void {
    $repository = app(WorkflowVersionRepository::class);

    expect($repository)
        ->toBeInstanceOf(EloquentWorkflowVersionRepository::class);
});

it('resolves the execution repository from the service container', function (): void {
    $repository = app(ExecutionRepository::class);

    expect($repository)
        ->toBeInstanceOf(EloquentExecutionRepository::class);
});

it('resolves the action handler registry from the service container', function (): void {
    $registry = app(ActionHandlerRegistry::class);

    expect($registry)
        ->toBeInstanceOf(ActionHandlerRegistry::class);
});

it('registers repository implementations and handler registry as singletons', function (): void {
    expect(app(WorkflowDefinitionRepository::class))
        ->toBe(app(WorkflowDefinitionRepository::class))
        ->and(app(WorkflowVersionRepository::class))
        ->toBe(app(WorkflowVersionRepository::class))
        ->and(app(ExecutionRepository::class))
        ->toBe(app(ExecutionRepository::class))
        ->and(app(ActionHandlerRegistry::class))
        ->toBe(app(ActionHandlerRegistry::class));
});
