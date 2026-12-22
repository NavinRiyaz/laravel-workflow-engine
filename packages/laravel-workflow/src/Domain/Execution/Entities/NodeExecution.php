<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Execution\Entities;

use DomainException;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\NodeExecutionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\WorkflowConfiguration;

final class NodeExecution
{
    private NodeExecutionStatus $status;

    /**
     * @var array<string, mixed>
     */
    private array $output;

    /**
     * @param  array<array-key, mixed>  $output
     */
    private function __construct(
        private readonly PublicId $id,
        private readonly PublicId $workflowInstanceId,
        private readonly PublicId $workflowNodeId,
        NodeExecutionStatus $status,
        array $output = [],
        private readonly ?PublicId $enteredViaTransitionId = null,
    ) {
        $this->status = $status;
        $this->output = (new WorkflowConfiguration($output))->toArray();
    }

    /**
     * @param  PublicId|null  $enteredViaTransitionId  The transition that led here, if any.
     */
    public static function create(
        PublicId $id,
        PublicId $workflowInstanceId,
        PublicId $workflowNodeId,
        ?PublicId $enteredViaTransitionId = null,
    ): self {
        return new self(
            id: $id,
            workflowInstanceId: $workflowInstanceId,
            workflowNodeId: $workflowNodeId,
            status: NodeExecutionStatus::Pending,
            enteredViaTransitionId: $enteredViaTransitionId,
        );
    }

    /**
     * @param  array<array-key, mixed>  $output
     */
    public static function reconstitute(
        PublicId $id,
        PublicId $workflowInstanceId,
        PublicId $workflowNodeId,
        NodeExecutionStatus $status,
        array $output = [],
        ?PublicId $enteredViaTransitionId = null,
    ): self {
        return new self(
            id: $id,
            workflowInstanceId: $workflowInstanceId,
            workflowNodeId: $workflowNodeId,
            status: $status,
            output: $output,
            enteredViaTransitionId: $enteredViaTransitionId,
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

    public function workflowNodeId(): PublicId
    {
        return $this->workflowNodeId;
    }

    /**
     * The transition followed to reach this execution; null for the start
     * node and for re-entry after resubmission.
     */
    public function enteredViaTransitionId(): ?PublicId
    {
        return $this->enteredViaTransitionId;
    }

    public function status(): NodeExecutionStatus
    {
        return $this->status;
    }

    /**
     * @return array<string, mixed>
     */
    public function output(): array
    {
        return $this->output;
    }

    public function start(): void
    {
        $this->ensureStatus(NodeExecutionStatus::Pending);

        $this->status = NodeExecutionStatus::Running;
    }

    /**
     * @param  array<array-key, mixed>  $output
     */
    public function wait(array $output = []): void
    {
        $this->ensureStatus(NodeExecutionStatus::Running);

        $this->output = (new WorkflowConfiguration($output))->toArray();
        $this->status = NodeExecutionStatus::Waiting;
    }

    public function resume(): void
    {
        $this->ensureStatus(NodeExecutionStatus::Waiting);

        $this->status = NodeExecutionStatus::Running;
    }

    /**
     * @param  array<array-key, mixed>  $output
     */
    public function complete(array $output = []): void
    {
        $this->ensureStatus(NodeExecutionStatus::Running);

        $this->output = (new WorkflowConfiguration($output))->toArray();
        $this->status = NodeExecutionStatus::Completed;
    }

    /**
     * End this execution because the task was returned for clarification (ADR-063).
     *
     * @param  array<array-key, mixed>  $output
     */
    public function returnForClarification(array $output): void
    {
        $this->ensureStatus(NodeExecutionStatus::Waiting);

        $this->output = (new WorkflowConfiguration($output))->toArray();
        $this->status = NodeExecutionStatus::Returned;
    }

    public function fail(): void
    {
        $this->ensureStatus(
            NodeExecutionStatus::Running,
            NodeExecutionStatus::Waiting,
        );

        $this->status = NodeExecutionStatus::Failed;
    }

    public function cancel(): void
    {
        $this->ensureStatus(
            NodeExecutionStatus::Pending,
            NodeExecutionStatus::Running,
            NodeExecutionStatus::Waiting,
        );

        $this->status = NodeExecutionStatus::Cancelled;
    }

    private function ensureStatus(
        NodeExecutionStatus ...$allowedStatuses,
    ): void {
        if (! in_array($this->status, $allowedStatuses, true)) {
            throw new DomainException(sprintf(
                'Cannot perform this operation while node execution is %s.',
                $this->status->value,
            ));
        }
    }
}
