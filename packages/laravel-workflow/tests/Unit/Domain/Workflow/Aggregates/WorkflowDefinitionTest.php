<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowDefinition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowDefinitionStatus;

it('creates a workflow definition with an active status', function (): void {
    $id = PublicId::fromString('01933b5e-7b00-7000-8000-000000000001');

    $definition = new WorkflowDefinition($id);

    expect($definition->id()->equals($id))->toBeTrue()
        ->and($definition->status())->toBe(WorkflowDefinitionStatus::Active);
});

it('preserves its public identity after retirement', function (): void {
    $id = PublicId::fromString('01933b5e-7b00-7000-8000-000000000002');

    $definition = new WorkflowDefinition($id);

    $definition->retire();

    expect($definition->id()->equals($id))->toBeTrue()
        ->and($definition->status())->toBe(WorkflowDefinitionStatus::Retired);
});

it('retires an active workflow definition', function (): void {
    $definition = new WorkflowDefinition(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000003')
    );

    $definition->retire();

    expect($definition->status())->toBe(WorkflowDefinitionStatus::Retired);
});

it('does not allow a retired definition to be retired again', function (): void {
    $definition = new WorkflowDefinition(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000004')
    );

    $definition->retire();

    expect(fn () => $definition->retire())
        ->toThrow(DomainException::class);
});

it('reconstitutes an active workflow definition', function (): void {
    $id = PublicId::fromString('01933b5e-7b00-7000-8000-000000000005');

    $definition = WorkflowDefinition::reconstitute(
        $id,
        WorkflowDefinitionStatus::Active,
    );

    expect($definition->id()->equals($id))->toBeTrue()
        ->and($definition->status())->toBe(WorkflowDefinitionStatus::Active);
});

it('reconstitutes a retired workflow definition without reactivating it', function (): void {
    $id = PublicId::fromString('01933b5e-7b00-7000-8000-000000000006');

    $definition = WorkflowDefinition::reconstitute(
        $id,
        WorkflowDefinitionStatus::Retired,
    );

    expect($definition->id()->equals($id))->toBeTrue()
        ->and($definition->status())->toBe(WorkflowDefinitionStatus::Retired);
});
