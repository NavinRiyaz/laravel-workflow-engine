<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionState;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Aggregates\WorkflowInstance;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowEventType;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Events\WorkflowEvent;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use Symfony\Component\Uid\Uuid;

function stateForInstance(string $instanceId): ExecutionState
{
    return new ExecutionState(new WorkflowInstance(
        id: PublicId::fromString($instanceId),
        workflowVersionId: PublicId::fromString('019a0000-0000-7000-8000-000000000600'),
        subjectType: 'application',
        subjectId: '1',
    ));
}

function eventForInstance(string $instanceId): WorkflowEvent
{
    return new WorkflowEvent(
        id: PublicId::fromString((string) Uuid::v7()),
        workflowInstanceId: PublicId::fromString($instanceId),
        type: WorkflowEventType::WorkflowStarted,
        occurredAt: new DateTimeImmutable('2026-12-22T10:00:00+00:00'),
    );
}

it('collects pending events and keeps them across other changes', function (): void {
    $instanceId = '019a0000-0000-7000-8000-000000000601';
    $first = eventForInstance($instanceId);
    $second = eventForInstance($instanceId);

    $state = stateForInstance($instanceId)
        ->withEvent($first)
        ->withRevision(3)
        ->withEvent($second);

    expect($state->pendingEvents())->toBe([$first, $second])
        ->and($state->revision())->toBe(3);
});

it('rejects an event for a different workflow instance', function (): void {
    expect(fn () => stateForInstance('019a0000-0000-7000-8000-000000000601')
        ->withEvent(eventForInstance('019a0000-0000-7000-8000-000000000602')))
        ->toThrow(InvalidArgumentException::class, 'A workflow event belongs to a different workflow instance.');
});
