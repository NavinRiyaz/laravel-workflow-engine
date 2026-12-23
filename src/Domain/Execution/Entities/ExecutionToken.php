<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Execution\Entities;

use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\ExecutionTokenStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\ValueObjects\ExecutionLease;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

final class ExecutionToken
{
    private ?ExecutionLease $lease;

    private function __construct(
        private readonly PublicId $id,
        private readonly PublicId $workflowInstanceId,
        private PublicId $currentWorkflowNodeId,
        private ExecutionTokenStatus $status,
        private int $attemptCount = 0,
        ?ExecutionLease $lease = null,
        private readonly ?PublicId $splitExecutionId = null,
    ) {
        if ($attemptCount < 0) {
            throw new InvalidArgumentException(
                'The execution token attempt count cannot be negative.'
            );
        }

        if ($lease !== null && $lease->attemptCount() !== $attemptCount) {
            throw new InvalidArgumentException(
                'The execution lease attempt count must match the token.'
            );
        }

        if (
            $lease !== null
            && $status !== ExecutionTokenStatus::Running
        ) {
            throw new InvalidArgumentException(
                'Only a running execution token can have an active lease.'
            );
        }

        $this->lease = $lease;
    }

    public static function create(
        PublicId $id,
        PublicId $workflowInstanceId,
        PublicId $initialWorkflowNodeId,
        ?PublicId $splitExecutionId = null,
    ): self {
        return new self(
            id: $id,
            workflowInstanceId: $workflowInstanceId,
            currentWorkflowNodeId: $initialWorkflowNodeId,
            status: ExecutionTokenStatus::Created,
            splitExecutionId: $splitExecutionId,
        );
    }

    public static function reconstitute(
        PublicId $id,
        PublicId $workflowInstanceId,
        PublicId $currentWorkflowNodeId,
        ExecutionTokenStatus $status,
        int $attemptCount = 0,
        ?ExecutionLease $lease = null,
        ?PublicId $splitExecutionId = null,
    ): self {
        return new self(
            id: $id,
            workflowInstanceId: $workflowInstanceId,
            currentWorkflowNodeId: $currentWorkflowNodeId,
            status: $status,
            attemptCount: $attemptCount,
            lease: $lease,
            splitExecutionId: $splitExecutionId,
        );
    }

    public function id(): PublicId
    {
        return $this->id;
    }

    public function workflowInstanceId(): PublicId
    {
        return $this->workflowInstanceId;
    }

    public function currentWorkflowNodeId(): PublicId
    {
        return $this->currentWorkflowNodeId;
    }

    /**
     * The node execution of the parallel split that started this branch,
     * or null for the main path (ADR-084).
     */
    public function splitExecutionId(): ?PublicId
    {
        return $this->splitExecutionId;
    }

    public function status(): ExecutionTokenStatus
    {
        return $this->status;
    }

    public function attemptCount(): int
    {
        return $this->attemptCount;
    }

    public function lease(): ?ExecutionLease
    {
        return $this->lease;
    }

    public function ready(): void
    {
        $this->ensureStatus(
            ExecutionTokenStatus::Created,
            ExecutionTokenStatus::Waiting,
        );

        $this->status = ExecutionTokenStatus::Ready;
        $this->lease = null;
    }

    /**
     * Start an internal execution step that does not invoke a user handler.
     */
    public function start(): void
    {
        $this->ensureStatus(ExecutionTokenStatus::Ready);

        $this->status = ExecutionTokenStatus::Running;
    }

    /**
     * Claim the token for a worker executing a user handler.
     */
    public function claim(
        PublicId $claimId,
        DateTimeImmutable $now,
        int $leaseDurationSeconds,
    ): void {
        $this->ensureStatus(ExecutionTokenStatus::Ready);

        $this->incrementAttemptCount();

        $this->lease = ExecutionLease::claim(
            claimId: $claimId,
            claimedAt: $now,
            leaseDurationSeconds: $leaseDurationSeconds,
            attemptCount: $this->attemptCount,
        );

        $this->status = ExecutionTokenStatus::Running;
    }

    /**
     * Renew the active worker's lease.
     */
    public function heartbeat(
        PublicId $claimId,
        DateTimeImmutable $now,
        int $leaseDurationSeconds,
    ): void {
        $this->ensureStatus(ExecutionTokenStatus::Running);

        $lease = $this->requireLease();

        if (! $lease->claimId()->equals($claimId)) {
            throw new DomainException(
                'The worker does not own the execution token.'
            );
        }

        $this->lease = $lease->renew(
            now: $now,
            leaseDurationSeconds: $leaseDurationSeconds,
        );
    }

    /**
     * Reclaim an expired token using a new worker claim.
     */
    public function recover(
        PublicId $newClaimId,
        DateTimeImmutable $now,
        int $leaseDurationSeconds,
    ): void {
        $this->ensureStatus(ExecutionTokenStatus::Running);

        $currentLease = $this->requireLease();

        if (! $currentLease->isExpired($now)) {
            throw new DomainException(
                'An execution token cannot be recovered before its lease expires.'
            );
        }

        if ($currentLease->claimId()->equals($newClaimId)) {
            throw new DomainException(
                'A recovered execution must have a new claim identifier.'
            );
        }

        $this->incrementAttemptCount();

        $this->lease = ExecutionLease::claim(
            claimId: $newClaimId,
            claimedAt: $now,
            leaseDurationSeconds: $leaseDurationSeconds,
            attemptCount: $this->attemptCount,
        );
    }

    public function wait(): void
    {
        $this->ensureStatus(ExecutionTokenStatus::Running);

        $this->status = ExecutionTokenStatus::Waiting;
        $this->lease = null;
    }

    public function resume(): void
    {
        $this->ensureStatus(ExecutionTokenStatus::Waiting);

        $this->status = ExecutionTokenStatus::Ready;
        $this->lease = null;
    }

    public function moveTo(PublicId $nextWorkflowNodeId): void
    {
        $this->ensureStatus(ExecutionTokenStatus::Running);

        $this->currentWorkflowNodeId = $nextWorkflowNodeId;
        $this->status = ExecutionTokenStatus::Ready;
        $this->attemptCount = 0;
        $this->lease = null;
    }

    public function complete(): void
    {
        $this->ensureStatus(ExecutionTokenStatus::Running);

        $this->status = ExecutionTokenStatus::Completed;
        $this->lease = null;
    }

    public function fail(): void
    {
        $this->ensureStatus(ExecutionTokenStatus::Running);

        $this->status = ExecutionTokenStatus::Failed;
        $this->lease = null;
    }

    public function cancel(): void
    {
        $this->ensureStatus(
            ExecutionTokenStatus::Created,
            ExecutionTokenStatus::Ready,
            ExecutionTokenStatus::Running,
            ExecutionTokenStatus::Waiting,
        );

        $this->status = ExecutionTokenStatus::Cancelled;
        $this->lease = null;
    }

    private function requireLease(): ExecutionLease
    {
        return $this->lease ?? throw new DomainException(
            'The running execution token has no active worker lease.'
        );
    }

    private function incrementAttemptCount(): void
    {
        if ($this->attemptCount === PHP_INT_MAX) {
            throw new DomainException(
                'The execution token attempt count cannot be incremented further.'
            );
        }

        $this->attemptCount++;
    }

    private function ensureStatus(
        ExecutionTokenStatus ...$allowedStatuses,
    ): void {
        if (! in_array($this->status, $allowedStatuses, true)) {
            throw new DomainException(sprintf(
                'Cannot perform this operation while execution token is %s.',
                $this->status->value,
            ));
        }
    }
}
