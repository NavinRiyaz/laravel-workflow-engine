<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Repositories;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\ExecutionRepository;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionState;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ExecutionAttemptsExceededException;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ExecutionConcurrencyException;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ExecutionTokenOwnershipException;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Aggregates\WorkflowInstance;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\ExecutionToken;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\NodeExecution;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\TaskAssignment;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\ExecutionTokenStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\NodeExecutionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\TaskAssignmentStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowInstanceStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Events\WorkflowEvent;
use NavinPrakash\LaravelWorkflow\Domain\Execution\ValueObjects\ExecutionContext;
use NavinPrakash\LaravelWorkflow\Domain\Execution\ValueObjects\ExecutionLease;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowVersionStatus;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\ExecutionTokenModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\NodeExecutionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\OutboxMessageModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\TaskAssignmentModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowHistoryModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowInstanceModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowNodeModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowTransitionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowVersionModel;

final class EloquentExecutionRepository implements ExecutionRepository
{
    public function create(ExecutionState $state): ExecutionState
    {
        if ($state->revision() !== 0) {
            throw new LogicException(
                'A new workflow execution must start at revision zero.'
            );
        }

        DB::transaction(function () use ($state): void {
            $version = WorkflowVersionModel::query()
                ->where(
                    'public_id',
                    $state->instance()->workflowVersionId()->toString(),
                )
                ->lockForUpdate()
                ->first();

            if ($version === null) {
                throw new LogicException(
                    'The workflow version for this execution does not exist.'
                );
            }

            if ($version->status !== WorkflowVersionStatus::Published->value) {
                throw new LogicException(
                    'A new execution requires a published workflow version.'
                );
            }

            $instance = WorkflowInstanceModel::query()->create([
                'public_id' => $state->instance()->id()->toString(),
                'workflow_version_id' => $version->getKey(),
                'subject_type' => $state->instance()->subjectType(),
                'subject_id' => $state->instance()->subjectId(),
                'started_by' => $state->instance()->startedBy(),
                'status' => $state->instance()->status()->value,
                'context' => $state->instance()->executionContext()->data(),
                'context_version' => $state->instance()->executionContext()->version(),
                'execution_revision' => 0,
                'cancelled_at' => $state->instance()->cancelledAt(),
                'cancelled_by' => $state->instance()->cancelledBy(),
                'cancellation_reason' => $state->instance()->cancellationReason(),
            ]);

            $nodeIds = $this->nodeIdMap((int) $version->getKey());

            foreach ($state->nodeExecutions() as $nodeExecution) {
                $this->persistNodeExecution(
                    $nodeExecution,
                    $instance,
                    (int) $version->getKey(),
                    $nodeIds,
                );
            }

            foreach ($state->executionTokens() as $token) {
                $this->persistExecutionToken(
                    $token,
                    $instance,
                    (int) $version->getKey(),
                    $nodeIds,
                );
            }

            $this->persistTaskAssignments($state->taskAssignments(), $instance);
            $this->persistEvents($state->pendingEvents(), $instance);
        });

        return $this->findById($state->instance()->id())
            ?? throw new LogicException(
                'The created workflow execution could not be reconstituted.'
            );
    }

    public function findById(PublicId $id): ?ExecutionState
    {
        $instance = WorkflowInstanceModel::query()
            ->where('public_id', $id->toString())
            ->first();

        if ($instance === null) {
            return null;
        }

        $version = WorkflowVersionModel::query()
            ->find($instance->workflow_version_id);

        if ($version === null) {
            throw new LogicException(
                'The workflow instance references a missing workflow version.'
            );
        }

        $workflowInstance = WorkflowInstance::reconstitute(
            id: PublicId::fromString((string) $instance->public_id),
            workflowVersionId: PublicId::fromString((string) $version->public_id),
            subjectType: (string) $instance->subject_type,
            subjectId: (string) $instance->subject_id,
            status: WorkflowInstanceStatus::from((string) $instance->status),
            executionContext: new ExecutionContext(
                version: (int) $instance->context_version,
                data: $instance->context ?? [],
            ),
            cancelledAt: $instance->cancelled_at,
            cancelledBy: $instance->cancelled_by,
            cancellationReason: $instance->cancellation_reason,
            startedBy: $instance->started_by,
        );

        $nodeIds = $this->nodeIdMap((int) $version->getKey());
        $nodeExecutions = [];
        $nodeExecutionPublicIds = [];

        /** @var array<int, string> $transitionPublicIds */
        $transitionPublicIds = WorkflowTransitionModel::query()
            ->where('workflow_version_id', $version->getKey())
            ->pluck('public_id', 'id')
            ->all();

        foreach (
            NodeExecutionModel::query()
                ->where('workflow_instance_id', $instance->getKey())
                ->orderBy('id')
                ->get() as $nodeExecutionModel
        ) {
            $nodeId = $this->publicNodeId(
                (int) $nodeExecutionModel->workflow_node_id,
                $nodeIds,
            );

            $nodeExecutionPublicIds[$nodeExecutionModel->id] = (string) $nodeExecutionModel->public_id;

            $nodeExecutions[] = NodeExecution::reconstitute(
                id: PublicId::fromString((string) $nodeExecutionModel->public_id),
                workflowInstanceId: $workflowInstance->id(),
                workflowNodeId: $nodeId,
                status: NodeExecutionStatus::from(
                    (string) $nodeExecutionModel->status
                ),
                output: $nodeExecutionModel->output ?? [],
                enteredViaTransitionId: $nodeExecutionModel->entered_via_transition_id === null
                    ? null
                    : PublicId::fromString(
                        $transitionPublicIds[$nodeExecutionModel->entered_via_transition_id]
                            ?? throw new LogicException(
                                'A node execution references a transition outside its workflow version.'
                            ),
                    ),
                dueAt: $nodeExecutionModel->due_at,
                remindAt: $nodeExecutionModel->remind_at,
                remindedAt: $nodeExecutionModel->reminded_at,
                overdueAt: $nodeExecutionModel->overdue_at,
            );
        }

        $executionTokens = [];

        foreach (
            ExecutionTokenModel::query()
                ->where('workflow_instance_id', $instance->getKey())
                ->orderBy('id')
                ->get() as $tokenModel
        ) {
            $currentNodeId = $this->publicNodeId(
                (int) $tokenModel->current_workflow_node_id,
                $nodeIds,
            );

            $leaseColumns = [
                $tokenModel->claim_id,
                $tokenModel->claimed_at,
                $tokenModel->heartbeat_at,
                $tokenModel->lease_expires_at,
            ];

            $hasLease = $tokenModel->claim_id !== null;

            foreach ($leaseColumns as $column) {
                if (($column !== null) !== $hasLease) {
                    throw new LogicException(
                        'An execution token contains incomplete lease data.'
                    );
                }
            }

            $lease = null;

            if ($hasLease) {
                if ((int) $tokenModel->attempt_count < 1) {
                    throw new LogicException(
                        'An execution token with an active lease must have at least one attempt.'
                    );
                }

                $claimedAt = $tokenModel->claimed_at;
                $heartbeatAt = $tokenModel->heartbeat_at;
                $expiresAt = $tokenModel->lease_expires_at;

                if (
                    $claimedAt === null
                    || $heartbeatAt === null
                    || $expiresAt === null
                ) {
                    throw new LogicException(
                        'An execution token contains incomplete lease timestamps.'
                    );
                }

                $lease = ExecutionLease::reconstitute(
                    claimId: PublicId::fromString((string) $tokenModel->claim_id),
                    claimedAt: DateTimeImmutable::createFromInterface($claimedAt),
                    heartbeatAt: DateTimeImmutable::createFromInterface($heartbeatAt),
                    expiresAt: DateTimeImmutable::createFromInterface($expiresAt),
                    attemptCount: (int) $tokenModel->attempt_count,
                );
            }

            $executionTokens[] = ExecutionToken::reconstitute(
                id: PublicId::fromString((string) $tokenModel->public_id),
                workflowInstanceId: $workflowInstance->id(),
                currentWorkflowNodeId: $currentNodeId,
                status: ExecutionTokenStatus::from(
                    (string) $tokenModel->status
                ),
                attemptCount: (int) $tokenModel->attempt_count,
                lease: $lease,
                splitExecutionId: $tokenModel->split_node_execution_id === null ? null : PublicId::fromString(
                    $nodeExecutionPublicIds[(int) $tokenModel->split_node_execution_id]
                        ?? throw new LogicException('An execution token references a node execution of another workflow instance.'),
                ),
            );
        }

        $taskAssignments = [];

        foreach (
            TaskAssignmentModel::query()
                ->where('workflow_instance_id', $instance->getKey())
                ->orderBy('id')
                ->get() as $assignmentModel
        ) {
            $taskAssignments[] = TaskAssignment::reconstitute(
                id: PublicId::fromString($assignmentModel->public_id),
                workflowInstanceId: $workflowInstance->id(),
                nodeExecutionId: PublicId::fromString(
                    $nodeExecutionPublicIds[$assignmentModel->node_execution_id]
                        ?? throw new LogicException(
                            'A task assignment references a node execution of another workflow instance.'
                        ),
                ),
                assignee: $assignmentModel->assignee,
                targetType: $assignmentModel->target_type,
                targetId: $assignmentModel->target_id,
                resolvedAt: DateTimeImmutable::createFromInterface($assignmentModel->resolved_at),
                status: TaskAssignmentStatus::from($assignmentModel->status),
                outcome: $assignmentModel->outcome,
                onBehalfOf: $assignmentModel->on_behalf_of,
            );
        }

        return new ExecutionState(
            instance: $workflowInstance,
            nodeExecutions: $nodeExecutions,
            executionTokens: $executionTokens,
            revision: (int) $instance->execution_revision,
            taskAssignments: $taskAssignments,
        );
    }

    public function save(
        ExecutionState $state,
        int $expectedRevision,
    ): ExecutionState {
        if ($expectedRevision < 0 || $state->revision() !== $expectedRevision) {
            throw ExecutionConcurrencyException::forInstance(
                $state->instance()->id()->toString()
            );
        }

        if ($expectedRevision === PHP_INT_MAX) {
            throw new LogicException(
                'The workflow execution revision cannot be incremented further.'
            );
        }

        DB::transaction(function () use ($state, $expectedRevision): void {
            $instance = WorkflowInstanceModel::query()
                ->where(
                    'public_id',
                    $state->instance()->id()->toString(),
                )
                ->lockForUpdate()
                ->first();

            if ($instance === null) {
                throw new LogicException(
                    'The workflow execution does not exist.'
                );
            }

            if ((int) $instance->execution_revision !== $expectedRevision) {
                throw ExecutionConcurrencyException::forInstance(
                    $state->instance()->id()->toString()
                );
            }

            $version = WorkflowVersionModel::query()
                ->find($instance->workflow_version_id);

            if (
                $version === null
                || (string) $version->public_id
                    !== $state->instance()->workflowVersionId()->toString()
            ) {
                throw new LogicException(
                    'The workflow execution cannot be moved to another workflow version.'
                );
            }

            $nodeIds = $this->nodeIdMap((int) $version->getKey());

            $instance->update([
                'status' => $state->instance()->status()->value,
                'context' => $state->instance()->executionContext()->data(),
                'context_version' => $state->instance()->executionContext()->version(),
                'cancelled_at' => $state->instance()->cancelledAt(),
                'cancelled_by' => $state->instance()->cancelledBy(),
                'cancellation_reason' => $state->instance()->cancellationReason(),
            ]);

            foreach ($state->nodeExecutions() as $nodeExecution) {
                $this->persistNodeExecution(
                    $nodeExecution,
                    $instance,
                    (int) $version->getKey(),
                    $nodeIds,
                );
            }

            foreach ($state->executionTokens() as $token) {
                $this->persistExecutionToken(
                    $token,
                    $instance,
                    (int) $version->getKey(),
                    $nodeIds,
                );
            }

            $this->persistTaskAssignments($state->taskAssignments(), $instance);
            $this->persistEvents($state->pendingEvents(), $instance);

            $instance->update([
                'execution_revision' => $expectedRevision + 1,
            ]);
        });

        return $this->findById($state->instance()->id())
            ?? throw new LogicException(
                'The saved workflow execution could not be reconstituted.'
            );
    }

    public function saveClaimed(
        ExecutionState $state,
        int $expectedRevision,
        PublicId $tokenId,
        PublicId $claimId,
        DateTimeImmutable $now,
    ): ExecutionState {
        $instanceId = $state->instance()->id();

        if ($expectedRevision < 0 || $state->revision() !== $expectedRevision) {
            throw ExecutionConcurrencyException::forInstance(
                $instanceId->toString()
            );
        }

        if ($expectedRevision === PHP_INT_MAX) {
            throw new LogicException(
                'The workflow execution revision cannot be incremented further.'
            );
        }

        DB::transaction(function () use (
            $state,
            $expectedRevision,
            $instanceId,
            $tokenId,
            $claimId,
            $now,
        ): void {
            $instance = WorkflowInstanceModel::query()
                ->where('public_id', $instanceId->toString())
                ->lockForUpdate()
                ->first();

            if ($instance === null) {
                throw new LogicException(
                    'The workflow execution does not exist.'
                );
            }

            if ((int) $instance->execution_revision !== $expectedRevision) {
                throw ExecutionConcurrencyException::forInstance(
                    $instanceId->toString()
                );
            }

            $tokenModel = ExecutionTokenModel::query()
                ->where('public_id', $tokenId->toString())
                ->where('workflow_instance_id', $instance->getKey())
                ->lockForUpdate()
                ->first();

            if (
                $tokenModel === null
                || $tokenModel->status !== ExecutionTokenStatus::Running->value
                || $tokenModel->claim_id !== $claimId->toString()
                || $tokenModel->lease_expires_at === null
                || $tokenModel->heartbeat_at === null
            ) {
                throw ExecutionTokenOwnershipException::forToken(
                    $tokenId->toString()
                );
            }

            $persistedExpiresAt = DateTimeImmutable::createFromInterface(
                $tokenModel->lease_expires_at
            );

            if ($persistedExpiresAt <= $now) {
                throw ExecutionTokenOwnershipException::forToken(
                    $tokenId->toString()
                );
            }

            $claimedToken = null;

            foreach ($state->executionTokens() as $candidate) {
                if ($candidate->id()->equals($tokenId)) {
                    $claimedToken = $candidate;

                    break;
                }
            }

            $lease = $claimedToken?->lease();

            if (
                $claimedToken === null
                || $claimedToken->status() === ExecutionTokenStatus::Running
                || $lease !== null
            ) {
                throw ExecutionTokenOwnershipException::forToken(
                    $tokenId->toString()
                );
            }

            $version = WorkflowVersionModel::query()
                ->find($instance->workflow_version_id);

            if (
                $version === null
                || (string) $version->public_id
                !== $state->instance()->workflowVersionId()->toString()
            ) {
                throw new LogicException(
                    'The workflow execution cannot be moved to another workflow version.'
                );
            }

            $nodeIds = $this->nodeIdMap((int) $version->getKey());

            $instance->update([
                'status' => $state->instance()->status()->value,
                'context' => $state->instance()->executionContext()->data(),
                'context_version' => $state->instance()->executionContext()->version(),
            ]);

            foreach ($state->nodeExecutions() as $nodeExecution) {
                $this->persistNodeExecution(
                    $nodeExecution,
                    $instance,
                    (int) $version->getKey(),
                    $nodeIds,
                );
            }

            foreach ($state->executionTokens() as $token) {
                $this->persistExecutionToken(
                    $token,
                    $instance,
                    (int) $version->getKey(),
                    $nodeIds,
                );
            }

            $this->persistTaskAssignments($state->taskAssignments(), $instance);
            $this->persistEvents($state->pendingEvents(), $instance);

            $instance->update([
                'execution_revision' => $expectedRevision + 1,
            ]);
        });

        return $this->findById($instanceId)
            ?? throw new LogicException(
                'The claimed workflow execution could not be reconstituted.'
            );
    }

    public function claimToken(
        ExecutionState $state,
        PublicId $tokenId,
        PublicId $claimId,
        DateTimeImmutable $now,
        int $leaseDurationSeconds,
        int $maxAttempts,
    ): ExecutionState {
        $instanceId = $state->instance()->id();

        if ($state->revision() === PHP_INT_MAX) {
            throw new LogicException(
                'The workflow execution revision cannot be incremented further.'
            );
        }

        if ($leaseDurationSeconds < 1 || $maxAttempts < 1) {
            throw new LogicException(
                'Execution lease configuration must contain positive values.'
            );
        }

        DB::transaction(function () use (
            $state,
            $instanceId,
            $tokenId,
            $claimId,
            $now,
            $leaseDurationSeconds,
            $maxAttempts,
        ): void {
            $instance = WorkflowInstanceModel::query()
                ->where('public_id', $instanceId->toString())
                ->lockForUpdate()
                ->first();

            if ($instance === null) {
                throw new LogicException(
                    'The workflow execution does not exist.'
                );
            }

            if ((int) $instance->execution_revision !== $state->revision()) {
                throw ExecutionConcurrencyException::forInstance(
                    $instanceId->toString()
                );
            }

            $tokenModel = ExecutionTokenModel::query()
                ->where('public_id', $tokenId->toString())
                ->where('workflow_instance_id', $instance->getKey())
                ->lockForUpdate()
                ->first();

            if ($tokenModel === null) {
                throw new LogicException(
                    'The requested execution token does not exist.'
                );
            }

            if ($tokenModel->status !== ExecutionTokenStatus::Ready->value) {
                throw ExecutionConcurrencyException::forInstance(
                    $instanceId->toString()
                );
            }

            $attemptCount = (int) $tokenModel->attempt_count;

            if ($attemptCount >= $maxAttempts) {
                throw ExecutionAttemptsExceededException::forToken(
                    $tokenId->toString(),
                    $maxAttempts,
                );
            }

            $currentState = $this->findById($instanceId);

            if (
                $currentState === null
                || $currentState->revision() !== $state->revision()
            ) {
                throw ExecutionConcurrencyException::forInstance(
                    $instanceId->toString()
                );
            }

            $token = null;

            foreach ($currentState->executionTokens() as $candidate) {
                if ($candidate->id()->equals($tokenId)) {
                    $token = $candidate;

                    break;
                }
            }

            if (
                $token === null
                || $token->status() !== ExecutionTokenStatus::Ready
                || $token->attemptCount() !== $attemptCount
            ) {
                throw ExecutionConcurrencyException::forInstance(
                    $instanceId->toString()
                );
            }

            $token->claim(
                claimId: $claimId,
                now: $now,
                leaseDurationSeconds: $leaseDurationSeconds,
            );

            $version = WorkflowVersionModel::query()
                ->find($instance->workflow_version_id);

            if ($version === null) {
                throw new LogicException(
                    'The workflow instance references a missing workflow version.'
                );
            }

            $nodeIds = $this->nodeIdMap((int) $version->getKey());

            foreach ($state->nodeExecutions() as $nodeExecution) {
                $this->persistNodeExecution(
                    $nodeExecution,
                    $instance,
                    (int) $version->getKey(),
                    $nodeIds,
                );
            }

            $this->persistExecutionToken(
                $token,
                $instance,
                (int) $version->getKey(),
                $nodeIds,
            );

            $instance->update([
                'execution_revision' => $state->revision() + 1,
            ]);
        });

        return $this->findById($instanceId)
            ?? throw new LogicException(
                'The claimed workflow execution could not be reconstituted.'
            );
    }

    public function heartbeatToken(
        PublicId $instanceId,
        PublicId $tokenId,
        PublicId $claimId,
        DateTimeImmutable $now,
        int $leaseDurationSeconds,
    ): ExecutionState {
        DB::transaction(function () use (
            $instanceId,
            $tokenId,
            $claimId,
            $now,
            $leaseDurationSeconds,
        ): void {
            $instance = WorkflowInstanceModel::query()
                ->where('public_id', $instanceId->toString())
                ->lockForUpdate()
                ->first();

            if ($instance === null) {
                throw new LogicException(
                    'The workflow execution does not exist.'
                );
            }

            $tokenModel = ExecutionTokenModel::query()
                ->where('public_id', $tokenId->toString())
                ->where('workflow_instance_id', $instance->getKey())
                ->lockForUpdate()
                ->first();

            if ($tokenModel === null) {
                throw new LogicException(
                    'The requested execution token does not exist.'
                );
            }

            $state = $this->findById($instanceId);

            if ($state === null) {
                throw new LogicException(
                    'The workflow execution could not be reconstituted.'
                );
            }

            $token = null;

            foreach ($state->executionTokens() as $candidate) {
                if ($candidate->id()->equals($tokenId)) {
                    $token = $candidate;

                    break;
                }
            }

            if (
                $token === null
                || $token->lease() === null
                || ! $token->lease()->claimId()->equals($claimId)
                || $token->lease()->isExpired($now)
            ) {
                throw ExecutionTokenOwnershipException::forToken(
                    $tokenId->toString()
                );
            }

            $token->heartbeat(
                claimId: $claimId,
                now: $now,
                leaseDurationSeconds: $leaseDurationSeconds,
            );

            $version = WorkflowVersionModel::query()
                ->find($instance->workflow_version_id);

            if ($version === null) {
                throw new LogicException(
                    'The workflow instance references a missing workflow version.'
                );
            }

            $this->persistExecutionToken(
                $token,
                $instance,
                (int) $version->getKey(),
                $this->nodeIdMap((int) $version->getKey()),
            );
        });

        return $this->findById($instanceId)
            ?? throw new LogicException(
                'The heartbeat execution state could not be reconstituted.'
            );
    }

    public function recoverToken(
        ExecutionState $state,
        PublicId $tokenId,
        PublicId $newClaimId,
        DateTimeImmutable $now,
        int $leaseDurationSeconds,
        int $maxAttempts,
        ?WorkflowEvent $attemptsExceededEvent = null,
    ): ExecutionState {
        $instanceId = $state->instance()->id();

        if ($state->revision() === PHP_INT_MAX) {
            throw new LogicException(
                'The workflow execution revision cannot be incremented further.'
            );
        }

        if ($leaseDurationSeconds < 1 || $maxAttempts < 1) {
            throw new LogicException(
                'Execution lease configuration must contain positive values.'
            );
        }

        $attemptsExceeded = DB::transaction(function () use (
            $state,
            $instanceId,
            $tokenId,
            $newClaimId,
            $now,
            $leaseDurationSeconds,
            $maxAttempts,
            $attemptsExceededEvent,
        ): bool {
            // 1. Lock workflow instance first.
            $instance = WorkflowInstanceModel::query()
                ->where('public_id', $instanceId->toString())
                ->lockForUpdate()
                ->first();

            if ($instance === null) {
                throw new LogicException(
                    'The workflow execution does not exist.'
                );
            }

            if ((int) $instance->execution_revision !== $state->revision()) {
                throw ExecutionConcurrencyException::forInstance(
                    $instanceId->toString()
                );
            }

            // 2. Lock execution token second.
            $tokenModel = ExecutionTokenModel::query()
                ->where('public_id', $tokenId->toString())
                ->where('workflow_instance_id', $instance->getKey())
                ->lockForUpdate()
                ->first();

            if ($tokenModel === null) {
                throw new LogicException(
                    'The requested execution token does not exist.'
                );
            }

            $attemptCount = (int) $tokenModel->attempt_count;

            // 3. Reconstitute the current execution state.
            $currentState = $this->findById($instanceId);

            if (
                $currentState === null
                || $currentState->revision() !== $state->revision()
            ) {
                throw ExecutionConcurrencyException::forInstance(
                    $instanceId->toString()
                );
            }

            // 4. Find the requested execution token.
            $token = null;

            foreach ($currentState->executionTokens() as $candidate) {
                if ($candidate->id()->equals($tokenId)) {
                    $token = $candidate;

                    break;
                }
            }

            if (
                $token === null
                || $token->status() !== ExecutionTokenStatus::Running
                || $token->attemptCount() !== $attemptCount
                || $token->lease() === null
            ) {
                throw ExecutionConcurrencyException::forInstance(
                    $instanceId->toString()
                );
            }

            $lease = $token->lease();

            // 5. Handle exhausted attempts.
            if ($attemptCount >= $maxAttempts) {
                if (! $lease->isExpired($now)) {
                    throw new \DomainException(
                        'An execution token cannot be recovered before its lease expires.'
                    );
                }

                $nodeExecution = null;

                foreach (
                    array_reverse($currentState->nodeExecutions()) as $candidate
                ) {
                    if (
                        $candidate->workflowNodeId()->equals(
                            $token->currentWorkflowNodeId()
                        )
                        && $candidate->status() === NodeExecutionStatus::Running
                    ) {
                        $nodeExecution = $candidate;

                        break;
                    }
                }

                if ($nodeExecution === null) {
                    throw new LogicException(
                        'The exhausted execution token has no active node execution.'
                    );
                }

                // Transition all three domain objects to Failed.
                $nodeExecution->fail();
                $token->fail();
                $currentState->instance()->fail();

                $version = WorkflowVersionModel::query()
                    ->find($instance->workflow_version_id);

                if ($version === null) {
                    throw new LogicException(
                        'The workflow instance references a missing workflow version.'
                    );
                }

                $nodeIds = $this->nodeIdMap((int) $version->getKey());

                // Persist the failed node execution.
                $this->persistNodeExecution(
                    $nodeExecution,
                    $instance,
                    (int) $version->getKey(),
                    $nodeIds,
                );

                // Persist the failed token and clear its lease.
                $this->persistExecutionToken(
                    $token,
                    $instance,
                    (int) $version->getKey(),
                    $nodeIds,
                );

                // Persist workflow failure and revision atomically.
                $instance->update([
                    'status' => $currentState->instance()->status()->value,
                    'context' => $currentState->instance()->executionContext()->data(),
                    'context_version' => $currentState->instance()->executionContext()->version(),
                    'execution_revision' => $state->revision() + 1,
                ]);

                if ($attemptsExceededEvent !== null) {
                    $this->persistEvents([$attemptsExceededEvent], $instance);
                }

                return true;
            }

            // 6. Recover normally when attempts remain.
            $token->recover(
                newClaimId: $newClaimId,
                now: $now,
                leaseDurationSeconds: $leaseDurationSeconds,
            );

            $version = WorkflowVersionModel::query()
                ->find($instance->workflow_version_id);

            if ($version === null) {
                throw new LogicException(
                    'The workflow instance references a missing workflow version.'
                );
            }

            $this->persistExecutionToken(
                $token,
                $instance,
                (int) $version->getKey(),
                $this->nodeIdMap((int) $version->getKey()),
            );

            $instance->update([
                'execution_revision' => $state->revision() + 1,
            ]);

            return false;
        });

        // 7. Throw only after the transaction has committed.
        if ($attemptsExceeded) {
            throw ExecutionAttemptsExceededException::forToken(
                $tokenId->toString(),
                $maxAttempts,
            );
        }

        return $this->findById($instanceId)
            ?? throw new LogicException(
                'The recovered workflow execution could not be reconstituted.'
            );
    }

    /**
     * Insert new assignments and update the status of existing ones.
     *
     * @param  list<TaskAssignment>  $assignments
     */
    private function persistTaskAssignments(array $assignments, WorkflowInstanceModel $instance): void
    {
        foreach ($assignments as $assignment) {
            $model = TaskAssignmentModel::query()
                ->where('public_id', $assignment->id()->toString())
                ->first();

            if ($model !== null) {
                if ($model->workflow_instance_id !== (int) $instance->getKey()) {
                    throw new LogicException(
                        'An existing task assignment cannot be moved to another workflow instance.'
                    );
                }

                if ($model->status !== $assignment->status()->value || $model->on_behalf_of !== $assignment->onBehalfOf()) {
                    $model->update([
                        'status' => $assignment->status()->value,
                        'outcome' => $assignment->outcome(),
                        'on_behalf_of' => $assignment->onBehalfOf(),
                    ]);
                }

                continue;
            }

            TaskAssignmentModel::query()->create([
                'public_id' => $assignment->id()->toString(),
                'workflow_instance_id' => $instance->getKey(),
                'node_execution_id' => NodeExecutionModel::query()
                    ->where('workflow_instance_id', $instance->getKey())
                    ->where('public_id', $assignment->nodeExecutionId()->toString())
                    ->value('id') ?? throw new LogicException(
                        'A task assignment references an unknown node execution.'
                    ),
                'assignee' => $assignment->assignee(),
                'target_type' => $assignment->targetType(),
                'target_id' => $assignment->targetId(),
                'status' => $assignment->status()->value,
                'outcome' => $assignment->outcome(),
                'on_behalf_of' => $assignment->onBehalfOf(),
                'resolved_at' => $assignment->resolvedAt(),
            ]);
        }
    }

    /**
     * Write events to history and the outbox inside the caller's transaction (ADR-066).
     *
     * @param  list<WorkflowEvent>  $events
     */
    private function persistEvents(array $events, WorkflowInstanceModel $instance): void
    {
        foreach ($events as $event) {
            if (! $event->workflowInstanceId()->equals(PublicId::fromString((string) $instance->public_id))) {
                throw new LogicException(
                    'A workflow event belongs to a different workflow instance.'
                );
            }

            $nodeExecutionId = null;

            if ($event->nodeExecutionId() !== null) {
                $nodeExecutionId = NodeExecutionModel::query()
                    ->where('workflow_instance_id', $instance->getKey())
                    ->where('public_id', $event->nodeExecutionId()->toString())
                    ->value('id') ?? throw new LogicException(
                        'A workflow event references an unknown node execution.'
                    );
            }

            WorkflowHistoryModel::query()->create([
                'public_id' => $event->id()->toString(),
                'workflow_instance_id' => $instance->getKey(),
                'node_execution_id' => $nodeExecutionId,
                'event_type' => $event->type()->value,
                'actor' => $event->actor(),
                'data' => $event->data(),
                'occurred_at' => $event->occurredAt(),
            ]);

            OutboxMessageModel::query()->create([
                'public_id' => $event->id()->toString(),
                'event_type' => $event->type()->value,
                'payload' => [
                    'event_id' => $event->id()->toString(),
                    'event_type' => $event->type()->value,
                    'workflow_instance_id' => $event->workflowInstanceId()->toString(),
                    'node_execution_id' => $event->nodeExecutionId()?->toString(),
                    'actor' => $event->actor(),
                    'data' => $event->data(),
                    'occurred_at' => $event->occurredAt()->format(DATE_ATOM),
                ],
                'occurred_at' => $event->occurredAt(),
            ]);
        }
    }

    /**
     * @return array<string, int>
     */
    private function nodeIdMap(int $workflowVersionId): array
    {
        $nodeIds = [];

        foreach (
            WorkflowNodeModel::query()
                ->where('workflow_version_id', $workflowVersionId)
                ->get(['id', 'public_id']) as $node
        ) {
            $nodeIds[(string) $node->public_id] = (int) $node->getKey();
        }

        return $nodeIds;
    }

    /**
     * @param  array<string, int>  $nodeIds
     */
    private function publicNodeId(int $internalNodeId, array $nodeIds): PublicId
    {
        $publicId = array_search($internalNodeId, $nodeIds, true);

        if ($publicId === false) {
            throw new LogicException(
                'An execution record references a node outside its workflow version.'
            );
        }

        return PublicId::fromString($publicId);
    }

    /**
     * @param  array<string, int>  $nodeIds
     */
    private function persistNodeExecution(
        NodeExecution $nodeExecution,
        WorkflowInstanceModel $instance,
        int $workflowVersionId,
        array $nodeIds,
    ): void {
        $nodeId = $nodeIds[$nodeExecution->workflowNodeId()->toString()] ?? null;

        if ($nodeId === null) {
            throw new LogicException(
                'A node execution references a node outside its workflow version.'
            );
        }

        $model = NodeExecutionModel::query()
            ->where('public_id', $nodeExecution->id()->toString())
            ->first();

        if ($model !== null) {
            if (
                (int) $model->workflow_instance_id !== (int) $instance->getKey()
                || (int) $model->workflow_version_id !== $workflowVersionId
                || (int) $model->workflow_node_id !== $nodeId
            ) {
                throw new LogicException(
                    'An existing node execution cannot be reassigned.'
                );
            }

            $model->update([
                'status' => $nodeExecution->status()->value,
                'output' => $nodeExecution->output(),
                ...$this->deadlineColumns($nodeExecution),
            ]);

            return;
        }

        $enteredViaTransitionId = null;
        $enteredVia = $nodeExecution->enteredViaTransitionId();

        if ($enteredVia !== null) {
            $enteredViaTransitionId = WorkflowTransitionModel::query()
                ->where('workflow_version_id', $workflowVersionId)
                ->where('public_id', $enteredVia->toString())
                ->value('id') ?? throw new LogicException(
                    'A node execution references a transition outside its workflow version.'
                );
        }

        NodeExecutionModel::query()->create([
            'public_id' => $nodeExecution->id()->toString(),
            'workflow_instance_id' => $instance->getKey(),
            'workflow_version_id' => $workflowVersionId,
            'workflow_node_id' => $nodeId,
            'entered_via_transition_id' => $enteredViaTransitionId,
            'status' => $nodeExecution->status()->value,
            'output' => $nodeExecution->output(),
            ...$this->deadlineColumns($nodeExecution),
        ]);
    }

    /**
     * @return array<string, DateTimeImmutable|null>
     */
    private function deadlineColumns(NodeExecution $nodeExecution): array
    {
        return [
            'due_at' => $nodeExecution->dueAt(),
            'remind_at' => $nodeExecution->remindAt(),
            'reminded_at' => $nodeExecution->remindedAt(),
            'overdue_at' => $nodeExecution->overdueAt(),
        ];
    }

    /**
     * @param  array<string, int>  $nodeIds
     */
    private function persistExecutionToken(
        ExecutionToken $token,
        WorkflowInstanceModel $instance,
        int $workflowVersionId,
        array $nodeIds,
    ): void {
        $nodeId = $nodeIds[$token->currentWorkflowNodeId()->toString()] ?? null;

        if ($nodeId === null) {
            throw new LogicException(
                'An execution token references a node outside its workflow version.'
            );
        }

        $model = ExecutionTokenModel::query()
            ->where('public_id', $token->id()->toString())
            ->first();

        if ($model !== null) {
            if (
                (int) $model->workflow_instance_id !== (int) $instance->getKey()
                || (int) $model->workflow_version_id !== $workflowVersionId
            ) {
                throw new LogicException(
                    'An existing execution token cannot be reassigned.'
                );
            }

            $lease = $token->lease();

            $model->update([
                'current_workflow_node_id' => $nodeId,
                'status' => $token->status()->value,
                'claim_id' => $lease?->claimId()->toString(),
                'claimed_at' => $lease?->claimedAt(),
                'heartbeat_at' => $lease?->heartbeatAt(),
                'lease_expires_at' => $lease?->expiresAt(),
                'attempt_count' => $token->attemptCount(),
            ]);

            return;
        }

        $lease = $token->lease();

        $splitExecutionId = $token->splitExecutionId();

        ExecutionTokenModel::query()->create([
            'public_id' => $token->id()->toString(),
            'workflow_instance_id' => $instance->getKey(),
            'workflow_version_id' => $workflowVersionId,
            'current_workflow_node_id' => $nodeId,
            'split_node_execution_id' => $splitExecutionId === null ? null : NodeExecutionModel::query()
                ->where('workflow_instance_id', $instance->getKey())
                ->where('public_id', $splitExecutionId->toString())
                ->value('id') ?? throw new LogicException('An execution token references an unknown split.'),
            'status' => $token->status()->value,
            'claim_id' => $lease?->claimId()->toString(),
            'claimed_at' => $lease?->claimedAt(),
            'heartbeat_at' => $lease?->heartbeatAt(),
            'lease_expires_at' => $lease?->expiresAt(),
            'attempt_count' => $token->attemptCount(),
        ]);
    }
}
