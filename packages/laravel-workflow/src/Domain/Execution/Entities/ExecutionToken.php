<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Execution\Entities;

use DomainException;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\ExecutionTokenStatus;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

final class ExecutionToken
{
    private function __construct(
        private readonly PublicId $id,
        private readonly PublicId $workflowInstanceId,
        private PublicId $currentWorkflowNodeId,
        private ExecutionTokenStatus $status,
    ) {}

    public static function create(
        PublicId $id,
        PublicId $workflowInstanceId,
        PublicId $initialWorkflowNodeId,
    ): self {
        return new self(
            id: $id,
            workflowInstanceId: $workflowInstanceId,
            currentWorkflowNodeId: $initialWorkflowNodeId,
            status: ExecutionTokenStatus::Created,
        );
    }

    public static function reconstitute(
        PublicId $id,
        PublicId $workflowInstanceId,
        PublicId $currentWorkflowNodeId,
        ExecutionTokenStatus $status,
    ): self {
        return new self(
            id: $id,
            workflowInstanceId: $workflowInstanceId,
            currentWorkflowNodeId: $currentWorkflowNodeId,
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

    public function currentWorkflowNodeId(): PublicId
    {
        return $this->currentWorkflowNodeId;
    }

    public function status(): ExecutionTokenStatus
    {
        return $this->status;
    }

    public function ready(): void
    {
        $this->ensureStatus(
            ExecutionTokenStatus::Created,
            ExecutionTokenStatus::Waiting,
        );

        $this->status = ExecutionTokenStatus::Ready;
    }

    public function start(): void
    {
        $this->ensureStatus(ExecutionTokenStatus::Ready);

        $this->status = ExecutionTokenStatus::Running;
    }

    public function wait(): void
    {
        $this->ensureStatus(ExecutionTokenStatus::Running);

        $this->status = ExecutionTokenStatus::Waiting;
    }

    public function resume(): void
    {
        $this->ensureStatus(ExecutionTokenStatus::Waiting);

        $this->status = ExecutionTokenStatus::Ready;
    }

    public function moveTo(PublicId $nextWorkflowNodeId): void
    {
        $this->ensureStatus(ExecutionTokenStatus::Running);

        $this->currentWorkflowNodeId = $nextWorkflowNodeId;
        $this->status = ExecutionTokenStatus::Ready;
    }

    public function complete(): void
    {
        $this->ensureStatus(ExecutionTokenStatus::Running);

        $this->status = ExecutionTokenStatus::Completed;
    }

    public function fail(): void
    {
        $this->ensureStatus(ExecutionTokenStatus::Running);

        $this->status = ExecutionTokenStatus::Failed;
    }

    public function cancel(): void
    {
        $this->ensureStatus(ExecutionTokenStatus::Waiting);

        $this->status = ExecutionTokenStatus::Cancelled;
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
