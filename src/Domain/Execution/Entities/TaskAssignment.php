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
    ) {
        if (trim($assignee) === '') {
            throw new DomainException('A task assignment requires an assignee.');
        }

        $this->resolvedAt = $resolvedAt->setTimezone(new DateTimeZone('UTC'));
        $this->status = $status;
    }

    public static function create(
        PublicId $id,
        PublicId $workflowInstanceId,
        PublicId $nodeExecutionId,
        string $assignee,
        string $targetType,
        string $targetId,
        DateTimeImmutable $resolvedAt,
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

    public function isActive(): bool
    {
        return $this->status === TaskAssignmentStatus::Active;
    }

    public function complete(): void
    {
        $this->assertActive();
        $this->status = TaskAssignmentStatus::Completed;
    }

    public function cancel(): void
    {
        $this->assertActive();
        $this->status = TaskAssignmentStatus::Cancelled;
    }

    private function assertActive(): void
    {
        if (! $this->isActive()) {
            throw new DomainException('Only an active task assignment can be changed.');
        }
    }
}
