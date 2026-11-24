<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Execution\Aggregates;

use DomainException;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowInstanceStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\ValueObjects\ExecutionContext;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

final class WorkflowInstance
{
    private WorkflowInstanceStatus $status;

    private ExecutionContext $executionContext;

    public function __construct(
        private readonly PublicId $id,
        private readonly PublicId $workflowVersionId,
        private readonly string $subjectType,
        private readonly string $subjectId,
        ?ExecutionContext $executionContext = null,
    ) {
        if (trim($subjectType) === '' || trim($subjectId) === '') {
            throw new DomainException(
                'A workflow instance requires a valid business subject reference.'
            );
        }

        $this->status = WorkflowInstanceStatus::Pending;
        $this->executionContext = $executionContext ?? new ExecutionContext;
    }

    public static function reconstitute(
        PublicId $id,
        PublicId $workflowVersionId,
        string $subjectType,
        string $subjectId,
        WorkflowInstanceStatus $status,
        ?ExecutionContext $executionContext = null,
    ): self {
        $instance = new self(
            $id,
            $workflowVersionId,
            $subjectType,
            $subjectId,
            $executionContext,
        );

        $instance->status = $status;

        return $instance;
    }

    public function id(): PublicId
    {
        return $this->id;
    }

    public function workflowVersionId(): PublicId
    {
        return $this->workflowVersionId;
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

    public function executionContext(): ExecutionContext
    {
        return $this->executionContext;
    }

    /**
     * Replace the complete execution context.
     *
     * @param  array<array-key, mixed>  $data
     */
    public function updateExecutionContext(
        int $expectedVersion,
        array $data,
    ): void {
        $this->executionContext = $this->executionContext->replace(
            expectedVersion: $expectedVersion,
            data: $data,
        );
    }

    public function start(): void
    {
        $this->ensureStatus(WorkflowInstanceStatus::Pending);

        $this->status = WorkflowInstanceStatus::Running;
    }

    public function wait(): void
    {
        $this->ensureStatus(WorkflowInstanceStatus::Running);

        $this->status = WorkflowInstanceStatus::Waiting;
    }

    public function resume(): void
    {
        $this->ensureStatus(WorkflowInstanceStatus::Waiting);

        $this->status = WorkflowInstanceStatus::Running;
    }

    public function complete(): void
    {
        $this->ensureStatus(WorkflowInstanceStatus::Running);

        $this->status = WorkflowInstanceStatus::Completed;
    }

    public function fail(): void
    {
        $this->ensureStatus(
            WorkflowInstanceStatus::Running,
            WorkflowInstanceStatus::Waiting,
        );

        $this->status = WorkflowInstanceStatus::Failed;
    }

    public function cancel(): void
    {
        $this->ensureStatus(
            WorkflowInstanceStatus::Pending,
            WorkflowInstanceStatus::Running,
            WorkflowInstanceStatus::Waiting,
        );

        $this->status = WorkflowInstanceStatus::Cancelled;
    }

    private function ensureStatus(
        WorkflowInstanceStatus ...$allowedStatuses,
    ): void {
        if (! in_array($this->status, $allowedStatuses, true)) {
            throw new DomainException(sprintf(
                'Cannot perform this operation while workflow instance is %s.',
                $this->status->value,
            ));
        }
    }
}
