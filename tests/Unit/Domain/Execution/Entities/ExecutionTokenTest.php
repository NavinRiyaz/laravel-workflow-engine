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

it('cancels tokens in every nonterminal state', function (): void {
    $createdToken = createExecutionToken();

    $readyToken = createExecutionToken();
    $readyToken->ready();

    $runningToken = createExecutionToken();
    $runningToken->ready();
    $runningToken->claim(
        PublicId::fromString((string) Uuid::v7()),
        new DateTimeImmutable('2026-11-26 10:00:00 UTC'),
        60,
    );

    $waitingToken = createExecutionToken();
    $waitingToken->ready();
    $waitingToken->start();
    $waitingToken->wait();

    foreach ([
        $createdToken,
        $readyToken,
        $runningToken,
        $waitingToken,
    ] as $token) {
        $token->cancel();

        expect($token->status())->toBe(ExecutionTokenStatus::Cancelled)
            ->and($token->lease())->toBeNull();
    }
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

it('claims a ready token with a worker lease', function (): void {
    $token = createExecutionToken();
    $claimId = PublicId::fromString((string) Uuid::v7());
    $now = new DateTimeImmutable('2026-11-26 10:00:00 UTC');

    $token->ready();
    $token->claim($claimId, $now, 60);

    expect($token->status())->toBe(ExecutionTokenStatus::Running)
        ->and($token->attemptCount())->toBe(1)
        ->and($token->lease()?->claimId()->equals($claimId))->toBeTrue();
});

it('renews a lease only for its current owner', function (): void {
    $token = createExecutionToken();
    $claimId = PublicId::fromString((string) Uuid::v7());

    $token->ready();
    $token->claim(
        $claimId,
        new DateTimeImmutable('2026-11-26 10:00:00 UTC'),
        60,
    );

    $token->heartbeat(
        $claimId,
        new DateTimeImmutable('2026-11-26 10:00:30 UTC'),
        60,
    );

    expect($token->lease()?->heartbeatAt()->getTimestamp())
        ->toBe((new DateTimeImmutable('2026-11-26 10:00:30 UTC'))->getTimestamp());

    $wrongClaimId = PublicId::fromString((string) Uuid::v7());

    expect(fn () => $token->heartbeat(
        $wrongClaimId,
        new DateTimeImmutable('2026-11-26 10:00:40 UTC'),
        60,
    ))->toThrow(DomainException::class);
});

it('recovers an expired token with a new claim', function (): void {
    $token = createExecutionToken();

    $firstClaimId = PublicId::fromString((string) Uuid::v7());
    $secondClaimId = PublicId::fromString((string) Uuid::v7());

    $token->ready();
    $token->claim(
        $firstClaimId,
        new DateTimeImmutable('2026-11-26 10:00:00 UTC'),
        60,
    );

    $token->recover(
        $secondClaimId,
        new DateTimeImmutable('2026-11-26 10:01:00 UTC'),
        60,
    );

    expect($token->attemptCount())->toBe(2)
        ->and($token->lease()?->claimId()->equals($secondClaimId))->toBeTrue()
        ->and($token->lease()?->claimId()->equals($firstClaimId))->toBeFalse()
        ->and($token->status())->toBe(ExecutionTokenStatus::Running);
});

it('rejects recovery before lease expiration', function (): void {
    $token = createExecutionToken();

    $claimId = PublicId::fromString((string) Uuid::v7());

    $token->ready();
    $token->claim(
        $claimId,
        new DateTimeImmutable('2026-11-26 10:00:00 UTC'),
        60,
    );

    expect(fn () => $token->recover(
        PublicId::fromString((string) Uuid::v7()),
        new DateTimeImmutable('2026-11-26 10:00:30 UTC'),
        60,
    ))->toThrow(DomainException::class);
});

it('clears the active lease when execution completes', function (): void {
    $token = createExecutionToken();

    $token->ready();
    $token->claim(
        PublicId::fromString((string) Uuid::v7()),
        new DateTimeImmutable('2026-11-26 10:00:00 UTC'),
        60,
    );

    $token->complete();

    expect($token->lease())->toBeNull()
        ->and($token->attemptCount())->toBe(1)
        ->and($token->status())->toBe(ExecutionTokenStatus::Completed);
});

it('resets the attempt count when moving to the next node', function (): void {
    $token = createExecutionToken();

    $firstClaimId = PublicId::fromString((string) Uuid::v7());
    $recoveryClaimId = PublicId::fromString((string) Uuid::v7());
    $nextNodeId = PublicId::fromString((string) Uuid::v7());

    $token->ready();

    $token->claim(
        $firstClaimId,
        new DateTimeImmutable('2026-11-26 10:00:00 UTC'),
        60,
    );

    $token->recover(
        $recoveryClaimId,
        new DateTimeImmutable('2026-11-26 10:01:00 UTC'),
        60,
    );

    expect($token->attemptCount())->toBe(2);

    $token->moveTo($nextNodeId);

    expect($token->currentWorkflowNodeId()->equals($nextNodeId))->toBeTrue()
        ->and($token->status())->toBe(ExecutionTokenStatus::Ready)
        ->and($token->attemptCount())->toBe(0)
        ->and($token->lease())->toBeNull();
});

it('remembers the parallel split that started a branch', function (): void {
    $splitExecutionId = PublicId::fromString((string) Uuid::v7());
    $branch = ExecutionToken::create(
        id: PublicId::fromString((string) Uuid::v7()),
        workflowInstanceId: PublicId::fromString((string) Uuid::v7()),
        initialWorkflowNodeId: PublicId::fromString((string) Uuid::v7()),
        splitExecutionId: $splitExecutionId,
    );

    expect($branch->splitExecutionId())->toBe($splitExecutionId)
        ->and(createExecutionToken()->splitExecutionId())->toBeNull();
});
