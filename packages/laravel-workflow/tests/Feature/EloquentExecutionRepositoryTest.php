<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionState;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ExecutionAttemptsExceededException;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ExecutionConcurrencyException;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ExecutionTokenOwnershipException;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Aggregates\WorkflowInstance;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\ExecutionToken;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\NodeExecution;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\ExecutionTokenStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\NodeExecutionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowInstanceStatus;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\ExecutionTokenModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\NodeExecutionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowDefinitionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowInstanceModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowNodeModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowVersionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Repositories\EloquentExecutionRepository;

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    $definition = WorkflowDefinitionModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'status' => 'active',
    ]);

    $version = WorkflowVersionModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'workflow_definition_id' => $definition->getKey(),
        'status' => 'published',
        'revision' => 1,
    ]);

    $startNode = WorkflowNodeModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $version->getKey(),
        'type' => 'core.start',
        'configuration' => [],
    ]);

    $endNode = WorkflowNodeModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $version->getKey(),
        'type' => 'core.end',
        'configuration' => [],
    ]);

    $this->workflowVersionId = PublicId::fromString(
        (string) $version->public_id
    );

    $this->startNodeId = PublicId::fromString(
        (string) $startNode->public_id
    );

    $this->endNodeId = PublicId::fromString(
        (string) $endNode->public_id
    );

    $this->repository = new EloquentExecutionRepository;
});

/**
 * Build a new execution state for the prepared published workflow.
 */
function makeExecutionState(
    PublicId $workflowVersionId,
    PublicId $nodeId,
    ?PublicId $instanceId = null,
): ExecutionState {
    $instanceId ??= PublicId::fromString((string) Str::uuid7());

    $instance = new WorkflowInstance(
        id: $instanceId,
        workflowVersionId: $workflowVersionId,
        subjectType: 'App\\Models\\Application',
        subjectId: 'application-1001',
    );

    $nodeExecution = NodeExecution::create(
        id: PublicId::fromString((string) Str::uuid7()),
        workflowInstanceId: $instanceId,
        workflowNodeId: $nodeId,
    );

    $token = ExecutionToken::create(
        id: PublicId::fromString((string) Str::uuid7()),
        workflowInstanceId: $instanceId,
        initialWorkflowNodeId: $nodeId,
    );

    return new ExecutionState(
        instance: $instance,
        nodeExecutions: [$nodeExecution],
        executionTokens: [$token],
    );
}

it('creates and reconstitutes a complete workflow execution', function (): void {
    $state = makeExecutionState(
        $this->workflowVersionId,
        $this->startNodeId,
    );

    $created = $this->repository->create($state);

    expect($created->revision())->toBe(0)
        ->and($created->instance()->status())
        ->toBe(WorkflowInstanceStatus::Pending)
        ->and($created->nodeExecutions())
        ->toHaveCount(1)
        ->and($created->executionTokens())
        ->toHaveCount(1)
        ->and($created->nodeExecutions()[0]->status())
        ->toBe(NodeExecutionStatus::Pending)
        ->and($created->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Created);

    $restored = $this->repository->findById(
        $created->instance()->id()
    );

    expect($restored)->not->toBeNull()
        ->and($restored->instance()->id()->toString())
        ->toBe($created->instance()->id()->toString())
        ->and($restored->instance()->workflowVersionId()->toString())
        ->toBe($this->workflowVersionId->toString())
        ->and($restored->revision())->toBe(0)
        ->and($restored->nodeExecutions())->toHaveCount(1)
        ->and($restored->nodeExecutions()[0]->output())
        ->toBe([])
        ->and($restored->executionTokens())->toHaveCount(1);
});

it('updates execution state atomically and increments its revision', function (): void {
    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $created->instance()->start();

    $output = [
        'verified' => true,
        'application' => [
            'id' => 'APP-1001',
            'status' => 'approved',
            'metadata' => [
                'reviewed_by' => 'admin',
            ],
        ],
    ];

    $created->nodeExecutions()[0]->start();
    $created->nodeExecutions()[0]->complete($output);

    $created->executionTokens()[0]->ready();
    $created->executionTokens()[0]->start();

    $saved = $this->repository->save($created, 0);

    expect($saved->revision())->toBe(1)
        ->and($saved->instance()->status())
        ->toBe(WorkflowInstanceStatus::Running)
        ->and($saved->nodeExecutions()[0]->status())
        ->toBe(NodeExecutionStatus::Completed)
        ->and($saved->nodeExecutions()[0]->output())
        ->toBe($output)
        ->and($saved->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Running);

    $instanceModel = WorkflowInstanceModel::query()
        ->where('public_id', $saved->instance()->id()->toString())
        ->firstOrFail();

    expect((int) $instanceModel->execution_revision)->toBe(1)
        ->and(NodeExecutionModel::query()->count())->toBe(1)
        ->and(ExecutionTokenModel::query()->count())->toBe(1);
});

it('rejects stale execution state without overwriting newer changes', function (): void {
    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $instanceId = $created->instance()->id();

    $stateA = $this->repository->findById($instanceId);
    $stateB = $this->repository->findById($instanceId);

    expect($stateA)->not->toBeNull()
        ->and($stateB)->not->toBeNull()
        ->and($stateA->revision())->toBe(0)
        ->and($stateB->revision())->toBe(0);

    $stateA->instance()->start();

    $this->repository->save($stateA, 0);

    $stateB->instance()->start();

    expect(fn () => $this->repository->save($stateB, 0))
        ->toThrow(ExecutionConcurrencyException::class);

    $persisted = $this->repository->findById($instanceId);

    expect($persisted->revision())->toBe(1)
        ->and($persisted->instance()->status())
        ->toBe(WorkflowInstanceStatus::Running);
});

it('rolls back execution creation when a node reference is invalid', function (): void {
    $state = makeExecutionState(
        $this->workflowVersionId,
        PublicId::fromString((string) Str::uuid7()),
    );

    expect(fn () => $this->repository->create($state))
        ->toThrow(LogicException::class);

    expect(
        WorkflowInstanceModel::query()
            ->where('public_id', $state->instance()->id()->toString())
            ->exists()
    )->toBeFalse();
});

it('persists and restores output from a waiting node execution', function (): void {
    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $output = [
        'approval_required' => true,
        'request' => [
            'reference' => 'APP-1001',
            'required_action' => 'manager_approval',
        ],
    ];

    $created->instance()->start();

    $nodeExecution = $created->nodeExecutions()[0];

    $nodeExecution->start();
    $nodeExecution->wait($output);

    $saved = $this->repository->save($created, 0);

    expect($saved->revision())->toBe(1)
        ->and($saved->nodeExecutions()[0]->status())
        ->toBe(NodeExecutionStatus::Waiting)
        ->and($saved->nodeExecutions()[0]->output())
        ->toBe($output);
});

it('persists and restores an active execution lease', function (): void {
    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $claimId = PublicId::fromString((string) Str::uuid7());

    $claimedAt = new DateTimeImmutable('2026-11-26T10:00:00+00:00');

    $heartbeatAt = new DateTimeImmutable('2026-11-26T10:00:30+00:00');

    $created->instance()->start();

    $token = $created->executionTokens()[0];

    $token->ready();
    $token->claim($claimId, $claimedAt, 60);
    $token->heartbeat($claimId, $heartbeatAt, 60);

    $saved = $this->repository->save($created, 0);

    $restoredToken = $saved->executionTokens()[0];
    $lease = $restoredToken->lease();

    expect($saved->revision())->toBe(1)
        ->and($restoredToken->status())
        ->toBe(ExecutionTokenStatus::Running)
        ->and($restoredToken->attemptCount())->toBe(1)
        ->and($lease)->not->toBeNull()
        ->and($lease->claimId()->toString())
        ->toBe($claimId->toString())
        ->and($lease->claimedAt()->getTimestamp())
        ->toBe($claimedAt->getTimestamp())
        ->and($lease->heartbeatAt()->getTimestamp())
        ->toBe($heartbeatAt->getTimestamp())
        ->and($lease->expiresAt()->getTimestamp())
        ->toBe($heartbeatAt->modify('+60 seconds')->getTimestamp());

    $model = ExecutionTokenModel::query()
        ->where('public_id', $restoredToken->id()->toString())
        ->firstOrFail();

    expect($model->claim_id)->toBe($claimId->toString())
        ->and($model->attempt_count)->toBe(1)
        ->and($model->lease_expires_at)->not->toBeNull();
});

it('clears a completed token lease while preserving its attempt count', function (): void {
    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $created->instance()->start();

    $token = $created->executionTokens()[0];

    $token->ready();
    $token->claim(
        PublicId::fromString((string) Str::uuid7()),
        new DateTimeImmutable('2026-11-26T10:00:00+00:00'),
        60,
    );

    $claimed = $this->repository->save($created, 0);

    $claimedToken = $claimed->executionTokens()[0];

    $claimedToken->complete();

    $completed = $this->repository->save($claimed, 1);

    $restoredToken = $completed->executionTokens()[0];

    expect($completed->revision())->toBe(2)
        ->and($restoredToken->status())
        ->toBe(ExecutionTokenStatus::Completed)
        ->and($restoredToken->attemptCount())->toBe(1)
        ->and($restoredToken->lease())->toBeNull();

    $model = ExecutionTokenModel::query()
        ->where('public_id', $restoredToken->id()->toString())
        ->firstOrFail();

    expect($model->claim_id)->toBeNull()
        ->and($model->claimed_at)->toBeNull()
        ->and($model->heartbeat_at)->toBeNull()
        ->and($model->lease_expires_at)->toBeNull()
        ->and($model->attempt_count)->toBe(1);
});

it('recovers a token after its execution lease expires', function (): void {
    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $originalClaimId = PublicId::fromString((string) Str::uuid7());
    $newClaimId = PublicId::fromString((string) Str::uuid7());

    $claimedAt = new DateTimeImmutable('2026-11-26T10:00:00+00:00');
    $recoveredAt = $claimedAt->modify('+61 seconds');

    $created->instance()->start();
    $created->nodeExecutions()[0]->start();

    $token = $created->executionTokens()[0];
    $token->ready();
    $token->claim($originalClaimId, $claimedAt, 60);

    $claimed = $this->repository->save($created, 0);

    $recovered = $this->repository->recoverToken(
        state: $claimed,
        tokenId: $token->id(),
        newClaimId: $newClaimId,
        now: $recoveredAt,
        leaseDurationSeconds: 60,
        maxAttempts: 3,
    );

    $recoveredToken = $recovered->executionTokens()[0];
    $lease = $recoveredToken->lease();

    expect($recovered->revision())->toBe(2)
        ->and($recoveredToken->status())
        ->toBe(ExecutionTokenStatus::Running)
        ->and($recoveredToken->attemptCount())->toBe(2)
        ->and($lease)->not->toBeNull()
        ->and($lease->claimId()->toString())
        ->toBe($newClaimId->toString())
        ->and($lease->claimedAt()->getTimestamp())
        ->toBe($recoveredAt->getTimestamp())
        ->and($recovered->nodeExecutions()[0]->status())
        ->toBe(NodeExecutionStatus::Running);
});

it('does not recover a token while its execution lease is still active', function (): void {
    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $originalClaimId = PublicId::fromString((string) Str::uuid7());

    $claimedAt = new DateTimeImmutable('2026-11-26T10:00:00+00:00');
    $recoveryAttemptAt = $claimedAt->modify('+30 seconds');

    $created->instance()->start();
    $created->nodeExecutions()[0]->start();

    $token = $created->executionTokens()[0];
    $token->ready();
    $token->claim($originalClaimId, $claimedAt, 60);

    $claimed = $this->repository->save($created, 0);

    expect(fn () => $this->repository->recoverToken(
        state: $claimed,
        tokenId: $token->id(),
        newClaimId: PublicId::fromString((string) Str::uuid7()),
        now: $recoveryAttemptAt,
        leaseDurationSeconds: 60,
        maxAttempts: 1,
    ))->toThrow(
        DomainException::class,
        'An execution token cannot be recovered before its lease expires.',
    );

    $persisted = $this->repository->findById($claimed->instance()->id());

    expect($persisted)->not->toBeNull()
        ->and($persisted->revision())->toBe(1)
        ->and($persisted->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Running)
        ->and($persisted->executionTokens()[0]->attemptCount())->toBe(1)
        ->and($persisted->executionTokens()[0]->lease()->claimId()->toString())
        ->toBe($originalClaimId->toString());
});

it('fails the execution atomically when recovery attempts are exhausted', function (): void {
    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $claimId = PublicId::fromString((string) Str::uuid7());

    $claimedAt = new DateTimeImmutable('2026-11-26T10:00:00+00:00');
    $recoveryAt = $claimedAt->modify('+61 seconds');

    $created->instance()->start();
    $created->nodeExecutions()[0]->start();

    $token = $created->executionTokens()[0];
    $token->ready();
    $token->claim($claimId, $claimedAt, 60);

    $claimed = $this->repository->save($created, 0);

    expect(fn () => $this->repository->recoverToken(
        state: $claimed,
        tokenId: $token->id(),
        newClaimId: PublicId::fromString((string) Str::uuid7()),
        now: $recoveryAt,
        leaseDurationSeconds: 60,
        maxAttempts: 1,
    ))->toThrow(ExecutionAttemptsExceededException::class);

    $persisted = $this->repository->findById(
        $claimed->instance()->id()
    );

    expect($persisted)->not->toBeNull()
        ->and($persisted->revision())->toBe(2)
        ->and($persisted->instance()->status())
        ->toBe(WorkflowInstanceStatus::Failed)
        ->and($persisted->nodeExecutions()[0]->status())
        ->toBe(NodeExecutionStatus::Failed)
        ->and($persisted->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Failed)
        ->and($persisted->executionTokens()[0]->attemptCount())->toBe(1)
        ->and($persisted->executionTokens()[0]->lease())->toBeNull();
});

it('rejects a heartbeat from the previous worker after token recovery', function (): void {
    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $originalClaimId = PublicId::fromString((string) Str::uuid7());
    $newClaimId = PublicId::fromString((string) Str::uuid7());

    $claimedAt = new DateTimeImmutable('2026-11-26T10:00:00+00:00');
    $recoveredAt = $claimedAt->modify('+61 seconds');
    $staleHeartbeatAt = $recoveredAt->modify('+1 second');

    $created->instance()->start();
    $created->nodeExecutions()[0]->start();

    $token = $created->executionTokens()[0];
    $token->ready();
    $token->claim($originalClaimId, $claimedAt, 60);

    $claimed = $this->repository->save($created, 0);

    $recovered = $this->repository->recoverToken(
        state: $claimed,
        tokenId: $token->id(),
        newClaimId: $newClaimId,
        now: $recoveredAt,
        leaseDurationSeconds: 60,
        maxAttempts: 3,
    );

    expect(fn () => $this->repository->heartbeatToken(
        instanceId: $recovered->instance()->id(),
        tokenId: $token->id(),
        claimId: $originalClaimId,
        now: $staleHeartbeatAt,
        leaseDurationSeconds: 60,
    ))->toThrow(ExecutionTokenOwnershipException::class);

    $persisted = $this->repository->findById(
        $recovered->instance()->id(),
    );

    expect($persisted)->not->toBeNull()
        ->and($persisted->revision())->toBe(2)
        ->and($persisted->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Running)
        ->and($persisted->executionTokens()[0]->attemptCount())
        ->toBe(2)
        ->and($persisted->executionTokens()[0]->lease()->claimId()->toString())
        ->toBe($newClaimId->toString())
        ->and($persisted->executionTokens()[0]->lease()->heartbeatAt()->getTimestamp())
        ->toBe($recoveredAt->getTimestamp());
});
