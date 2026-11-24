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
