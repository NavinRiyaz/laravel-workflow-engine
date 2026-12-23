<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Execution\Entities;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\TaskAssignmentStatus;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

/**
 * A snapshot of one actor assigned to one human-task execution (ADR-021, ADR-074).
 */
final class TaskAssignment
{
    private TaskAssignmentStatus $status;

    private ?string $outcome;

    private ?string $onBehalfOf;

    private readonly DateTimeImmutable $resolvedAt;

    private function __construct(
        private readonly PublicId $id,
        private readonly PublicId $workflowInstanceId,
        private readonly PublicId $nodeExecutionId,
        private readonly string $assignee,
        private readonly string $targetType,
        private readonly string $targetId,
        DateTimeImmutable $resolvedAt,
        TaskAssignmentStatus $status,
        ?string $outcome,
        ?string $onBehalfOf,
    ) {
        if (trim($assignee) === '') {
            throw new DomainException('A task assignment requires an assignee.');
        }

        $this->resolvedAt = $resolvedAt->setTimezone(new DateTimeZone('UTC'));
        $this->status = $status;
        $this->outcome = $outcome;
        $this->onBehalfOf = $onBehalfOf;
    }

    public static function create(
        PublicId $id,
        PublicId $workflowInstanceId,
        PublicId $nodeExecutionId,
        string $assignee,
        string $targetType,
        string $targetId,
        DateTimeImmutable $resolvedAt,
        ?string $onBehalfOf = null,
    ): self {
        return new self(
            id: $id,
            workflowInstanceId: $workflowInstanceId,
            nodeExecutionId: $nodeExecutionId,
            assignee: $assignee,
            targetType: $targetType,
            targetId: $targetId,
            resolvedAt: $resolvedAt,
            status: TaskAssignmentStatus::Active,
            outcome: null,
            onBehalfOf: $onBehalfOf,
        );
    }

    public static function reconstitute(
        PublicId $id,
        PublicId $workflowInstanceId,
        PublicId $nodeExecutionId,
        string $assignee,
        string $targetType,
        string $targetId,
        DateTimeImmutable $resolvedAt,
        TaskAssignmentStatus $status,
        ?string $outcome,
        ?string $onBehalfOf = null,
    ): self {
        return new self(
            id: $id,
            workflowInstanceId: $workflowInstanceId,
            nodeExecutionId: $nodeExecutionId,
            assignee: $assignee,
            targetType: $targetType,
            targetId: $targetId,
            resolvedAt: $resolvedAt,
            status: $status,
            outcome: $outcome,
            onBehalfOf: $onBehalfOf,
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

    public function nodeExecutionId(): PublicId
    {
        return $this->nodeExecutionId;
    }

    public function assignee(): string
    {
        return $this->assignee;
    }

    public function targetType(): string
    {
        return $this->targetType;
    }

    public function targetId(): string
    {
        return $this->targetId;
    }

    public function resolvedAt(): DateTimeImmutable
    {
        return $this->resolvedAt;
    }

    public function status(): TaskAssignmentStatus
    {
        return $this->status;
    }

    /**
     * The outcome this assignee chose, or null when they did not decide.
     */
    public function outcome(): ?string
    {
        return $this->outcome;
    }

    /**
     * The original assignee this delegate acts for, or null (ADR-082).
     */
    public function onBehalfOf(): ?string
    {
        return $this->onBehalfOf;
    }

    /**
     * Whether this assignment counts as one seat of the task. A reassigned,
     * delegated or taken-back assignment passed its seat on, so moving a task
     * never adds a vote.
     */
    public function holdsSeat(): bool
    {
        return $this->status === TaskAssignmentStatus::Active
            || $this->status === TaskAssignmentStatus::Completed;
    }

    public function isActive(): bool
    {
        return $this->status === TaskAssignmentStatus::Active;
    }

    /**
     * @param  ?string  $outcome  The outcome chosen; null when the task was returned.
     */
    public function complete(?string $outcome = null): void
    {
        $this->assertActive();
        $this->status = TaskAssignmentStatus::Completed;
        $this->outcome = $outcome;
    }

    public function cancel(): void
    {
        $this->assertActive();
        $this->status = TaskAssignmentStatus::Cancelled;
    }

    public function reassign(): void
    {
        $this->assertActive();
        $this->status = TaskAssignmentStatus::Reassigned;
    }

    public function delegate(): void
    {
        $this->assertActive();

        if ($this->onBehalfOf !== null) {
            throw new DomainException('A delegate cannot delegate the task again.');
        }

        $this->status = TaskAssignmentStatus::Delegated;
    }

    /**
     * Give a closed, undecided assignment back its seat, for example when a
     * delegation is taken back or a task moves back to an earlier assignee.
     */
    public function reactivate(?string $onBehalfOf = null): void
    {
        if ($this->isActive() || $this->status === TaskAssignmentStatus::Completed) {
            throw new DomainException('Only a closed, undecided task assignment can be reactivated.');
        }

        $this->status = TaskAssignmentStatus::Active;
        $this->onBehalfOf = $onBehalfOf;
    }

    private function assertActive(): void
    {
        if (! $this->isActive()) {
            throw new DomainException('Only an active task assignment can be changed.');
        }
    }
}
