<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\NodeExecution;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\NodeExecutionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use Symfony\Component\Uid\Uuid;

function createNodeExecution(): NodeExecution
{
    return NodeExecution::create(
        id: PublicId::fromString((string) Uuid::v7()),
        workflowInstanceId: PublicId::fromString((string) Uuid::v7()),
        workflowNodeId: PublicId::fromString((string) Uuid::v7()),
    );
}

it('creates a pending node execution', function (): void {
    $execution = createNodeExecution();

    expect($execution->status())->toBe(NodeExecutionStatus::Pending)
        ->and($execution->id())->toBeInstanceOf(PublicId::class)
        ->and($execution->workflowInstanceId())->toBeInstanceOf(PublicId::class)
        ->and($execution->workflowNodeId())->toBeInstanceOf(PublicId::class);
});

it('starts a pending node execution', function (): void {
    $execution = createNodeExecution();

    $execution->start();

    expect($execution->status())->toBe(NodeExecutionStatus::Running);
});

it('supports waiting and resuming a node execution', function (): void {
    $execution = createNodeExecution();

    $execution->start();
    $execution->wait();

    expect($execution->status())->toBe(NodeExecutionStatus::Waiting);

    $execution->resume();

    expect($execution->status())->toBe(NodeExecutionStatus::Running);
});

it('completes a running node execution', function (): void {
    $execution = createNodeExecution();

    $execution->start();
    $execution->complete();

    expect($execution->status())->toBe(NodeExecutionStatus::Completed);
});

it('fails a running node execution', function (): void {
    $execution = createNodeExecution();

    $execution->start();
    $execution->fail();

    expect($execution->status())->toBe(NodeExecutionStatus::Failed);
});

it('fails a waiting node execution', function (): void {
    $execution = createNodeExecution();

    $execution->start();
    $execution->wait();
    $execution->fail();

    expect($execution->status())->toBe(NodeExecutionStatus::Failed);
});

it('cancels node executions in every nonterminal state', function (): void {
    $pendingExecution = createNodeExecution();

    $runningExecution = createNodeExecution();
    $runningExecution->start();

    $waitingExecution = createNodeExecution();
    $waitingExecution->start();
    $waitingExecution->wait();

    foreach ([
        $pendingExecution,
        $runningExecution,
        $waitingExecution,
    ] as $execution) {
        $execution->cancel();

        expect($execution->status())->toBe(NodeExecutionStatus::Cancelled);
    }
});

it('rejects cancellation of completed and failed node executions', function (): void {
    $completedExecution = createNodeExecution();
    $completedExecution->start();
    $completedExecution->complete();

    $failedExecution = createNodeExecution();
    $failedExecution->start();
    $failedExecution->fail();

    expect(fn () => $completedExecution->cancel())
        ->toThrow(DomainException::class)
        ->and(fn () => $failedExecution->cancel())
        ->toThrow(DomainException::class);
});

it('rejects repeated cancellation of a node execution', function (): void {
    $execution = createNodeExecution();

    $execution->cancel();

    expect($execution->status())->toBe(NodeExecutionStatus::Cancelled)
        ->and(fn () => $execution->cancel())
        ->toThrow(DomainException::class);
});

it('rejects invalid lifecycle transitions', function (): void {
    $execution = createNodeExecution();

    expect(fn () => $execution->complete())
        ->toThrow(DomainException::class);

    $execution->start();
    $execution->complete();

    expect(fn () => $execution->fail())
        ->toThrow(DomainException::class);

    expect(fn () => $execution->start())
        ->toThrow(DomainException::class);
});

it('reconstitutes an existing node execution', function (): void {
    $id = PublicId::fromString((string) Uuid::v7());
    $instanceId = PublicId::fromString((string) Uuid::v7());
    $nodeId = PublicId::fromString((string) Uuid::v7());

    $execution = NodeExecution::reconstitute(
        id: $id,
        workflowInstanceId: $instanceId,
        workflowNodeId: $nodeId,
        status: NodeExecutionStatus::Completed,
    );

    expect($execution->id()->equals($id))->toBeTrue()
        ->and($execution->workflowInstanceId()->equals($instanceId))->toBeTrue()
        ->and($execution->workflowNodeId()->equals($nodeId))->toBeTrue()
        ->and($execution->status())->toBe(NodeExecutionStatus::Completed);
});

it('returns a waiting node execution for clarification', function (): void {
    $execution = createNodeExecution();
    $execution->start();
    $execution->wait();

    $execution->returnForClarification(['reason' => 'Missing site plan.']);

    expect($execution->status())->toBe(NodeExecutionStatus::Returned)
        ->and($execution->output())->toBe(['reason' => 'Missing site plan.']);
});

it('returns only a waiting node execution for clarification', function (): void {
    $execution = createNodeExecution();
    $execution->start();

    expect(fn () => $execution->returnForClarification([]))
        ->toThrow(DomainException::class);
});

it('does not cancel a returned node execution', function (): void {
    $execution = createNodeExecution();
    $execution->start();
    $execution->wait();
    $execution->returnForClarification([]);

    expect(fn () => $execution->cancel())
        ->toThrow(DomainException::class);
});

it('records the transition it was entered through', function (): void {
    $transitionId = PublicId::fromString((string) Uuid::v7());

    $created = NodeExecution::create(
        id: PublicId::fromString((string) Uuid::v7()),
        workflowInstanceId: PublicId::fromString((string) Uuid::v7()),
        workflowNodeId: PublicId::fromString((string) Uuid::v7()),
        enteredViaTransitionId: $transitionId,
    );

    $reconstituted = NodeExecution::reconstitute(
        id: $created->id(),
        workflowInstanceId: $created->workflowInstanceId(),
        workflowNodeId: $created->workflowNodeId(),
        status: NodeExecutionStatus::Pending,
        enteredViaTransitionId: $transitionId,
    );

    expect($created->enteredViaTransitionId()?->equals($transitionId))->toBeTrue()
        ->and($reconstituted->enteredViaTransitionId()?->equals($transitionId))->toBeTrue()
        ->and(createNodeExecution()->enteredViaTransitionId())->toBeNull();
});

it('records a reminder and the overdue time once, only while waiting', function (): void {
    $execution = createNodeExecution();
    $execution->start();
    $execution->wait();
    $execution->scheduleDeadline(
        new DateTimeImmutable('2026-12-27T09:00:00+00:00'),
        new DateTimeImmutable('2026-12-26T09:00:00+00:00'),
    );
    $before = new DateTimeImmutable('2026-12-25T09:00:00+00:00');
    $after = new DateTimeImmutable('2026-12-28T09:00:00+00:00');

    expect($execution->needsReminder($before))->toBeFalse()
        ->and($execution->isNewlyOverdue($before))->toBeFalse()
        ->and($execution->needsReminder($after))->toBeTrue();

    $execution->markReminded($after);
    $execution->markOverdue($after);

    expect($execution->remindedAt())->toBe($after)
        ->and($execution->overdueAt())->toBe($after)
        ->and(fn () => $execution->markReminded($after))->toThrow(DomainException::class)
        ->and(fn () => $execution->markOverdue($after))->toThrow(DomainException::class);

    $execution->resume();

    expect(fn () => $execution->scheduleDeadline($after, null))->toThrow(DomainException::class);
});
