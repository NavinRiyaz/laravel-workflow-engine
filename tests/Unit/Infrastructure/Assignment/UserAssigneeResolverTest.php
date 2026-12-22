<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Application\Exceptions\UnresolvableAssignmentTarget;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Aggregates\WorkflowInstance;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\AssignmentTarget;
use NavinPrakash\LaravelWorkflow\Infrastructure\Assignment\UserAssigneeResolver;

function resolverInstance(): WorkflowInstance
{
    return new WorkflowInstance(
        id: PublicId::fromString('019a0000-0000-7000-8000-000000000901'),
        workflowVersionId: PublicId::fromString('019a0000-0000-7000-8000-000000000902'),
        subjectType: 'application',
        subjectId: '1',
    );
}

it('resolves a user target to its actor identifier', function (): void {
    expect((new UserAssigneeResolver)->resolve(new AssignmentTarget('user', 'user:42'), resolverInstance()))
        ->toBe(['user:42']);
});

it('refuses every other target type', function (): void {
    expect(fn () => (new UserAssigneeResolver)->resolve(new AssignmentTarget('role', 'clerk'), resolverInstance()))
        ->toThrow(UnresolvableAssignmentTarget::class, 'No assignee resolver handles assignment targets of type "role".');
});
