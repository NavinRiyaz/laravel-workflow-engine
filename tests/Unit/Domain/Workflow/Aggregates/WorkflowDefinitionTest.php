<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowDefinition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowDefinitionStatus;

it('creates a workflow definition with an active status', function (): void {
    $id = PublicId::fromString('01933b5e-7b00-7000-8000-000000000001');

    $definition = new WorkflowDefinition($id, testWorkflowKey(), 'Test workflow');

    expect($definition->id()->equals($id))->toBeTrue()
        ->and($definition->status())->toBe(WorkflowDefinitionStatus::Active);
});

it('preserves its public identity after retirement', function (): void {
    $id = PublicId::fromString('01933b5e-7b00-7000-8000-000000000002');

    $definition = new WorkflowDefinition($id, testWorkflowKey(), 'Test workflow');

    $definition->retire();

    expect($definition->id()->equals($id))->toBeTrue()
        ->and($definition->status())->toBe(WorkflowDefinitionStatus::Retired);
});

it('retires an active workflow definition', function (): void {
    $definition = new WorkflowDefinition(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000003'),
        testWorkflowKey(),
        'Test workflow',
    );

    $definition->retire();

    expect($definition->status())->toBe(WorkflowDefinitionStatus::Retired);
});

it('does not allow a retired definition to be retired again', function (): void {
    $definition = new WorkflowDefinition(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000004'),
        testWorkflowKey(),
        'Test workflow',
    );

    $definition->retire();

    expect(fn () => $definition->retire())
        ->toThrow(DomainException::class);
});

it('reconstitutes an active workflow definition', function (): void {
    $id = PublicId::fromString('01933b5e-7b00-7000-8000-000000000005');

    $definition = WorkflowDefinition::reconstitute(
        $id,
        testWorkflowKey(),
        'Test workflow',
        WorkflowDefinitionStatus::Active,
    );

    expect($definition->id()->equals($id))->toBeTrue()
        ->and($definition->status())->toBe(WorkflowDefinitionStatus::Active);
});

it('reconstitutes a retired workflow definition without reactivating it', function (): void {
    $id = PublicId::fromString('01933b5e-7b00-7000-8000-000000000006');

    $definition = WorkflowDefinition::reconstitute(
        $id,
        testWorkflowKey(),
        'Test workflow',
        WorkflowDefinitionStatus::Retired,
    );

    expect($definition->id()->equals($id))->toBeTrue()
        ->and($definition->status())->toBe(WorkflowDefinitionStatus::Retired);
});

it('keeps its key and name', function (): void {
    $definition = new WorkflowDefinition(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000007'),
        'licence_application_2',
        'Licence application',
    );

    expect($definition->key())->toBe('licence_application_2')
        ->and($definition->name())->toBe('Licence application');
});

it('rejects a key that is not a lowercase identifier', function (string $key): void {
    expect(fn () => new WorkflowDefinition(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000008'),
        $key,
        'Licence application',
    ))->toThrow(InvalidArgumentException::class);
})->with([
    'empty' => [''],
    'uppercase' => ['Licence'],
    'starts with a digit' => ['2licence'],
    'hyphen' => ['licence-application'],
    'too long' => [str_repeat('a', 101)],
]);

it('rejects a blank or overlong name', function (string $name): void {
    expect(fn () => new WorkflowDefinition(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000009'),
        'licence_application',
        $name,
    ))->toThrow(InvalidArgumentException::class);
})->with([
    'blank' => ['   '],
    'too long' => [str_repeat('a', 256)],
]);
