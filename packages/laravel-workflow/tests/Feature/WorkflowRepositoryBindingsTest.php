<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowDefinitionRepository;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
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

it('registers repository implementations as singletons', function (): void {
    expect(app(WorkflowDefinitionRepository::class))
        ->toBe(app(WorkflowDefinitionRepository::class))
        ->and(app(WorkflowVersionRepository::class))
        ->toBe(app(WorkflowVersionRepository::class));
});
