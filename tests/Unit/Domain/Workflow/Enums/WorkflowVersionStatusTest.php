<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowVersionStatus;

it('defines the three workflow version lifecycle states', function (): void {
    expect(WorkflowVersionStatus::cases())
        ->toHaveCount(3)
        ->toContain(
            WorkflowVersionStatus::Draft,
            WorkflowVersionStatus::Published,
            WorkflowVersionStatus::Retired,
        );
});

it('uses the expected persisted values', function (): void {
    expect(WorkflowVersionStatus::Draft->value)->toBe('draft')
        ->and(WorkflowVersionStatus::Published->value)->toBe('published')
        ->and(WorkflowVersionStatus::Retired->value)->toBe('retired');
});
