<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\DTOs;

use DateTimeImmutable;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

/**
 * A human task waiting for one assignee (ADR-075).
 */
final readonly class OpenTask
{
    /**
     * @param  list<string>  $outcomes
     */
    public function __construct(
        private PublicId $assignmentId,
        private PublicId $workflowInstanceId,
        private PublicId $nodeExecutionId,
        private PublicId $workflowNodeId,
        private ?string $title,
        private string $subjectType,
        private string $subjectId,
        private array $outcomes,
        private DateTimeImmutable $assignedAt,
        private ?string $onBehalfOf = null,
        private ?DateTimeImmutable $dueAt = null,
    ) {}

    /**
     * Also the cursor for the next page.
     */
    public function assignmentId(): PublicId
    {
        return $this->assignmentId;
    }

    public function workflowInstanceId(): PublicId
    {
        return $this->workflowInstanceId;
    }

    public function nodeExecutionId(): PublicId
    {
        return $this->nodeExecutionId;
    }

    public function workflowNodeId(): PublicId
    {
        return $this->workflowNodeId;
    }

    public function title(): ?string
    {
        return $this->title;
    }

    public function subjectType(): string
    {
        return $this->subjectType;
    }

    public function subjectId(): string
    {
        return $this->subjectId;
    }

    /**
     * @return list<string>
     */
    public function outcomes(): array
    {
        return $this->outcomes;
    }

    public function assignedAt(): DateTimeImmutable
    {
        return $this->assignedAt;
    }

    /**
     * The assignee this task's delegate acts for, or null (ADR-082).
     */
    /**
     * When the task is due (ADR-086), or null without a deadline.
     */
    public function dueAt(): ?DateTimeImmutable
    {
        return $this->dueAt;
    }

    public function onBehalfOf(): ?string
    {
        return $this->onBehalfOf;
    }
}
