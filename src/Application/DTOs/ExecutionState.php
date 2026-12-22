<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\DTOs;

use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Aggregates\WorkflowInstance;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\ExecutionToken;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\NodeExecution;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\TaskAssignment;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Events\WorkflowEvent;

final readonly class ExecutionState
{
    /**
     * @param  array<NodeExecution>  $nodeExecutions
     * @param  array<ExecutionToken>  $executionTokens
     * @param  list<WorkflowEvent>  $pendingEvents  Events saved with the next state change.
     * @param  list<TaskAssignment>  $taskAssignments
     */
    public function __construct(
        private WorkflowInstance $instance,
        private array $nodeExecutions = [],
        private array $executionTokens = [],
        private int $revision = 0,
        private array $pendingEvents = [],
        private array $taskAssignments = [],
    ) {
        if ($revision < 0) {
            throw new InvalidArgumentException(
                'Execution revision cannot be negative.'
            );
        }

        foreach ($nodeExecutions as $nodeExecution) {

            if (
                ! $nodeExecution->workflowInstanceId()->equals(
                    $instance->id()
                )
            ) {
                throw new InvalidArgumentException(
                    'A node execution belongs to a different workflow instance.'
                );
            }
        }

        foreach ($taskAssignments as $assignment) {
            if (! $assignment->workflowInstanceId()->equals($instance->id())) {
                throw new InvalidArgumentException(
                    'A task assignment belongs to a different workflow instance.'
                );
            }
        }

        foreach ($executionTokens as $token) {

            if (! $token->workflowInstanceId()->equals($instance->id())) {
                throw new InvalidArgumentException(
                    'An execution token belongs to a different workflow instance.'
                );
            }
        }
    }

    public function instance(): WorkflowInstance
    {
        return $this->instance;
    }

    /**
     * @return array<NodeExecution>
     */
    public function nodeExecutions(): array
    {
        return $this->nodeExecutions;
    }

    /**
     * @return array<ExecutionToken>
     */
    public function executionTokens(): array
    {
        return $this->executionTokens;
    }

    public function revision(): int
    {
        return $this->revision;
    }

    /**
     * @return list<TaskAssignment>
     */
    public function taskAssignments(): array
    {
        return $this->taskAssignments;
    }

    /**
     * Active assignments of one node execution.
     *
     * @return list<TaskAssignment>
     */
    public function activeAssignmentsFor(NodeExecution $nodeExecution): array
    {
        return array_values(array_filter(
            $this->taskAssignments,
            fn (TaskAssignment $assignment): bool => $assignment->isActive()
                && $assignment->nodeExecutionId()->equals($nodeExecution->id()),
        ));
    }

    public function withTaskAssignment(TaskAssignment $assignment): self
    {
        return new self(
            instance: $this->instance,
            nodeExecutions: $this->nodeExecutions,
            executionTokens: $this->executionTokens,
            revision: $this->revision,
            pendingEvents: $this->pendingEvents,
            taskAssignments: [...$this->taskAssignments, $assignment],
        );
    }

    /**
     * @return list<WorkflowEvent>
     */
    public function pendingEvents(): array
    {
        return $this->pendingEvents;
    }

    public function withEvent(WorkflowEvent $event): self
    {
        if (! $event->workflowInstanceId()->equals($this->instance->id())) {
            throw new InvalidArgumentException(
                'A workflow event belongs to a different workflow instance.'
            );
        }

        return new self(
            instance: $this->instance,
            nodeExecutions: $this->nodeExecutions,
            executionTokens: $this->executionTokens,
            revision: $this->revision,
            pendingEvents: [...$this->pendingEvents, $event],
            taskAssignments: $this->taskAssignments,
        );
    }

    public function withRevision(int $revision): self
    {
        return new self(
            instance: $this->instance,
            nodeExecutions: $this->nodeExecutions,
            executionTokens: $this->executionTokens,
            revision: $revision,
            pendingEvents: $this->pendingEvents,
            taskAssignments: $this->taskAssignments,
        );
    }

    public function withNodeExecution(NodeExecution $nodeExecution): self
    {
        return new self(
            instance: $this->instance,
            nodeExecutions: [...$this->nodeExecutions, $nodeExecution],
            executionTokens: $this->executionTokens,
            revision: $this->revision,
            pendingEvents: $this->pendingEvents,
            taskAssignments: $this->taskAssignments,
        );
    }

    public function withExecutionToken(ExecutionToken $executionToken): self
    {
        return new self(
            instance: $this->instance,
            nodeExecutions: $this->nodeExecutions,
            executionTokens: [...$this->executionTokens, $executionToken],
            revision: $this->revision,
            pendingEvents: $this->pendingEvents,
            taskAssignments: $this->taskAssignments,
        );
    }

    public function withInstance(WorkflowInstance $instance): self
    {
        return new self(
            instance: $instance,
            nodeExecutions: $this->nodeExecutions,
            executionTokens: $this->executionTokens,
            revision: $this->revision,
            pendingEvents: $this->pendingEvents,
            taskAssignments: $this->taskAssignments,
        );
    }
}
