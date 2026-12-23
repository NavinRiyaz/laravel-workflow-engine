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

it('passes its seat on when reassigned or delegated', function (string $method, TaskAssignmentStatus $status): void {
    $assignment = createTaskAssignment();

    $assignment->{$method}();

    expect($assignment->status())->toBe($status)
        ->and($assignment->holdsSeat())->toBeFalse();
})->with([
    'reassigned' => ['reassign', TaskAssignmentStatus::Reassigned],
    'delegated' => ['delegate', TaskAssignmentStatus::Delegated],
]);

it('holds a seat while active or decided, but not once taken back', function (): void {
    $decided = createTaskAssignment();
    $decided->complete('approved');
    $takenBack = createTaskAssignment();
    $takenBack->cancel();

    expect(createTaskAssignment()->holdsSeat())->toBeTrue()
        ->and($decided->holdsSeat())->toBeTrue()
        ->and($takenBack->holdsSeat())->toBeFalse();
});

it('records whom a delegate acts for and refuses to delegate again', function (): void {
    $delegate = TaskAssignment::create(
        id: PublicId::fromString('019a0000-0000-7000-8000-000000000704'),
        workflowInstanceId: PublicId::fromString('019a0000-0000-7000-8000-000000000702'),
        nodeExecutionId: PublicId::fromString('019a0000-0000-7000-8000-000000000703'),
        assignee: 'deputy:1',
        targetType: 'delegated_from',
        targetId: 'clerk:1',
        resolvedAt: new DateTimeImmutable('2026-12-23T10:00:00Z'),
        onBehalfOf: 'clerk:1',
    );

    expect($delegate->onBehalfOf())->toBe('clerk:1')
        ->and(createTaskAssignment()->onBehalfOf())->toBeNull()
        ->and(fn () => $delegate->delegate())->toThrow(DomainException::class, 'A delegate cannot delegate the task again.');
});

it('reactivates a closed assignment that did not decide', function (): void {
    $assignment = createTaskAssignment();
    $assignment->reassign();

    $assignment->reactivate('clerk:2');

    expect($assignment->isActive())->toBeTrue()
        ->and($assignment->onBehalfOf())->toBe('clerk:2');
});

it('does not reactivate an active or decided assignment', function (Closure $prepare): void {
    $assignment = createTaskAssignment();
    $prepare($assignment);

    expect(fn () => $assignment->reactivate())
        ->toThrow(DomainException::class, 'Only a closed, undecided task assignment can be reactivated.');
})->with([
    'active' => [fn (TaskAssignment $assignment) => null],
    'decided' => [fn (TaskAssignment $assignment) => $assignment->complete('approved')],
]);
