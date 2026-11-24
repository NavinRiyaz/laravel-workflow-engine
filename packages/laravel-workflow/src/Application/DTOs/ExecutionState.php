<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\DTOs;

use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Aggregates\WorkflowInstance;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\ExecutionToken;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\NodeExecution;

final readonly class ExecutionState
{
    /**
     * @param  array<NodeExecution>  $nodeExecutions
     * @param  array<ExecutionToken>  $executionTokens
     */
    public function __construct(
        private WorkflowInstance $instance,
        private array $nodeExecutions = [],
        private array $executionTokens = [],
        private int $revision = 0,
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

    public function withRevision(int $revision): self
    {
        return new self(
            instance: $this->instance,
            nodeExecutions: $this->nodeExecutions,
            executionTokens: $this->executionTokens,
            revision: $revision,
        );
    }

    public function withNodeExecution(NodeExecution $nodeExecution): self
    {
        return new self(
            instance: $this->instance,
            nodeExecutions: [...$this->nodeExecutions, $nodeExecution],
            executionTokens: $this->executionTokens,
            revision: $this->revision,
        );
    }

    public function withExecutionToken(ExecutionToken $executionToken): self
    {
        return new self(
            instance: $this->instance,
            nodeExecutions: $this->nodeExecutions,
            executionTokens: [...$this->executionTokens, $executionToken],
            revision: $this->revision,
        );
    }

    public function withInstance(WorkflowInstance $instance): self
    {
        return new self(
            instance: $instance,
            nodeExecutions: $this->nodeExecutions,
            executionTokens: $this->executionTokens,
            revision: $this->revision,
        );
    }
}
