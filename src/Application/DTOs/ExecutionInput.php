<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\DTOs;

use NavinPrakash\LaravelWorkflow\Domain\Execution\ValueObjects\ExecutionContext;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;

final readonly class ExecutionInput
{
    public function __construct(
        private PublicId $workflowInstanceId,
        private PublicId $tokenId,
        private PublicId $claimId,
        private PublicId $nodeExecutionId,
        private WorkflowNode $node,
        private ExecutionContext $context,
    ) {}

    public function workflowInstanceId(): PublicId
    {
        return $this->workflowInstanceId;
    }

    public function tokenId(): PublicId
    {
        return $this->tokenId;
    }

    public function claimId(): PublicId
    {
        return $this->claimId;
    }

    public function nodeExecutionId(): PublicId
    {
        return $this->nodeExecutionId;
    }

    public function node(): WorkflowNode
    {
        return $this->node;
    }

    public function context(): ExecutionContext
    {
        return $this->context;
    }
}
