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
     * @param  list<WaitingTaskView>  $waitingTasks  Human tasks the workflow waits at.
     */
    public function __construct(
        private PublicId $id,
        private string $workflowKey,
        private int $versionNumber,
        private string $subjectType,
        private string $subjectId,
        private WorkflowInstanceStatus $status,
        private array $waitingTasks,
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
     * The human tasks the workflow waits at; several in parallel branches.
     *
     * @return list<WaitingTaskView>
     */
    public function waitingTasks(): array
    {
        return $this->waitingTasks;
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
