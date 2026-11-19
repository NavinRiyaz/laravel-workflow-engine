<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowDefinitionStatus;

it('defines the active status', function (): void {
    expect(WorkflowDefinitionStatus::Active->value)->toBe('active');
});

it('defines the retired status', function (): void {
    expect(WorkflowDefinitionStatus::Retired->value)->toBe('retired');
});

it('contains exactly the two supported lifecycle states', function (): void {
    expect(WorkflowDefinitionStatus::cases())->toHaveCount(2);
});
