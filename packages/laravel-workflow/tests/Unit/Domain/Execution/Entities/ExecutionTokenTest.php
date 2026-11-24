<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\ExecutionToken;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\ExecutionTokenStatus;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use Symfony\Component\Uid\Uuid;

function createExecutionToken(): ExecutionToken
{
    return ExecutionToken::create(
        id: PublicId::fromString((string) Uuid::v7()),
        workflowInstanceId: PublicId::fromString((string) Uuid::v7()),
        initialWorkflowNodeId: PublicId::fromString((string) Uuid::v7()),
    );
}

it('creates a token in created status', function (): void {
    $token = createExecutionToken();

    expect($token->status())->toBe(ExecutionTokenStatus::Created)
        ->and($token->id())->toBeInstanceOf(PublicId::class)
        ->and($token->workflowInstanceId())->toBeInstanceOf(PublicId::class)
        ->and($token->currentWorkflowNodeId())->toBeInstanceOf(PublicId::class);
});

it('transitions from created to ready', function (): void {
    $token = createExecutionToken();

    $token->ready();

    expect($token->status())->toBe(ExecutionTokenStatus::Ready);
});

it('starts a ready token', function (): void {
    $token = createExecutionToken();

    $token->ready();
    $token->start();

    expect($token->status())->toBe(ExecutionTokenStatus::Running);
});

it('supports waiting and resuming', function (): void {
    $token = createExecutionToken();

    $token->ready();
    $token->start();
    $token->wait();

    expect($token->status())->toBe(ExecutionTokenStatus::Waiting);

    $token->resume();

    expect($token->status())->toBe(ExecutionTokenStatus::Ready);
});

it('moves a running token to the next node', function (): void {
    $token = createExecutionToken();

    $nextNodeId = PublicId::fromString((string) Uuid::v7());

    $token->ready();
    $token->start();
    $token->moveTo($nextNodeId);

    expect($token->currentWorkflowNodeId()->equals($nextNodeId))->toBeTrue()
        ->and($token->status())->toBe(ExecutionTokenStatus::Ready);
});

it('completes a running token', function (): void {
    $token = createExecutionToken();

    $token->ready();
    $token->start();
    $token->complete();

    expect($token->status())->toBe(ExecutionTokenStatus::Completed);
});

it('fails a running token', function (): void {
    $token = createExecutionToken();

    $token->ready();
    $token->start();
    $token->fail();

    expect($token->status())->toBe(ExecutionTokenStatus::Failed);
});

it('cancels a waiting token', function (): void {
    $token = createExecutionToken();

    $token->ready();
    $token->start();
    $token->wait();
    $token->cancel();

    expect($token->status())->toBe(ExecutionTokenStatus::Cancelled);
});

it('reconstitutes an existing token', function (): void {
    $id = PublicId::fromString((string) Uuid::v7());
    $instanceId = PublicId::fromString((string) Uuid::v7());
    $nodeId = PublicId::fromString((string) Uuid::v7());

    $token = ExecutionToken::reconstitute(
        id: $id,
        workflowInstanceId: $instanceId,
        currentWorkflowNodeId: $nodeId,
        status: ExecutionTokenStatus::Running,
    );

    expect($token->id()->equals($id))->toBeTrue()
        ->and($token->workflowInstanceId()->equals($instanceId))->toBeTrue()
        ->and($token->currentWorkflowNodeId()->equals($nodeId))->toBeTrue()
        ->and($token->status())->toBe(ExecutionTokenStatus::Running);
});

it('rejects invalid lifecycle transitions', function (): void {
    $token = createExecutionToken();

    expect(fn () => $token->start())->toThrow(DomainException::class)
        ->and(fn () => $token->moveTo(
            PublicId::fromString((string) Uuid::v7())
        ))->toThrow(DomainException::class);

    $token->ready();
    $token->start();
    $token->complete();

    expect(fn () => $token->fail())->toThrow(DomainException::class)
        ->and(fn () => $token->ready())->toThrow(DomainException::class);
});
