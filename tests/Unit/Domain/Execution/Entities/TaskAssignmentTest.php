<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\TaskAssignment;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\TaskAssignmentStatus;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

function createTaskAssignment(string $assignee = 'clerk:1'): TaskAssignment
{
    return TaskAssignment::create(
        id: PublicId::fromString('019a0000-0000-7000-8000-000000000701'),
        workflowInstanceId: PublicId::fromString('019a0000-0000-7000-8000-000000000702'),
        nodeExecutionId: PublicId::fromString('019a0000-0000-7000-8000-000000000703'),
        assignee: $assignee,
        targetType: 'role',
        targetId: 'junior_clerk',
        resolvedAt: new DateTimeImmutable('2026-12-22T15:00:00+05:30'),
    );
}

it('starts active with its source and a UTC resolution time', function (): void {
    $assignment = createTaskAssignment();

    expect($assignment->status())->toBe(TaskAssignmentStatus::Active)
        ->and($assignment->isActive())->toBeTrue()
        ->and($assignment->assignee())->toBe('clerk:1')
        ->and($assignment->targetType())->toBe('role')
        ->and($assignment->targetId())->toBe('junior_clerk')
        ->and($assignment->resolvedAt()->format(DATE_ATOM))->toBe('2026-12-22T09:30:00+00:00');
});

it('records the outcome an assignee chose', function (): void {
    $assignment = createTaskAssignment();

    expect($assignment->outcome())->toBeNull();

    $assignment->complete('approved');

    expect($assignment->outcome())->toBe('approved');
});

it('can be completed or cancelled once', function (string $first, TaskAssignmentStatus $expected): void {
    $assignment = createTaskAssignment();

    $assignment->{$first}();

    expect($assignment->status())->toBe($expected)
        ->and(fn () => $assignment->complete())
        ->toThrow(DomainException::class, 'Only an active task assignment can be changed.')
        ->and(fn () => $assignment->cancel())
        ->toThrow(DomainException::class, 'Only an active task assignment can be changed.');
})->with([
    'completed' => ['complete', TaskAssignmentStatus::Completed],
    'cancelled' => ['cancel', TaskAssignmentStatus::Cancelled],
]);

it('requires an assignee', function (): void {
    expect(fn () => createTaskAssignment(' '))
        ->toThrow(DomainException::class, 'A task assignment requires an assignee.');
});
