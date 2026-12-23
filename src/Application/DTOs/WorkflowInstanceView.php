<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\DTOs;

use DateTimeImmutable;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowInstanceStatus;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

/**
 * A workflow instance as runtime screens show it (ADR-078).
 */
final readonly class WorkflowInstanceView
{
    /**
     * @param  list<string>  $outcomes  Outcomes of the waiting human task.
     * @param  list<string>  $assignees  Active assignees of the waiting human task.
     * @param  array{required: int, received: int}|null  $approvals  Votes of a multi-approval task.
     * @param  array<string, string>  $onBehalfOf  Active delegates of the waiting task => the assignee each acts for.
     */
    public function __construct(
        private PublicId $id,
        private string $workflowKey,
        private int $versionNumber,
        private string $subjectType,
        private string $subjectId,
        private WorkflowInstanceStatus $status,
        private ?PublicId $waitingNodeId,
        private ?string $waitingTaskTitle,
        private array $outcomes,
        private array $assignees,
        private ?array $approvals,
        private array $onBehalfOf,
        private DateTimeImmutable $startedAt,
        private DateTimeImmutable $updatedAt,
    ) {}

    public function id(): PublicId
    {
        return $this->id;
    }

    public function workflowKey(): string
    {
        return $this->workflowKey;
    }

    public function versionNumber(): int
    {
        return $this->versionNumber;
    }

    public function subjectType(): string
    {
        return $this->subjectType;
    }

    public function subjectId(): string
    {
        return $this->subjectId;
    }

    public function status(): WorkflowInstanceStatus
    {
        return $this->status;
    }

    /**
     * The human task the workflow waits at, if any.
     */
    public function waitingNodeId(): ?PublicId
    {
        return $this->waitingNodeId;
    }

    public function waitingTaskTitle(): ?string
    {
        return $this->waitingTaskTitle;
    }

    /**
     * @return list<string>
     */
    public function outcomes(): array
    {
        return $this->outcomes;
    }

    /**
     * @return list<string>
     */
    public function assignees(): array
    {
        return $this->assignees;
    }

    /**
     * @return array{required: int, received: int}|null
     */
    public function approvals(): ?array
    {
        return $this->approvals;
    }

    /**
     * @return array<string, string>
     */
    public function onBehalfOf(): array
    {
        return $this->onBehalfOf;
    }

    public function startedAt(): DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
