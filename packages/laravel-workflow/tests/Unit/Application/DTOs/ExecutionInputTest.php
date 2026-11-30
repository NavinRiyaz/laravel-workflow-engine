<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionInput;
use NavinPrakash\LaravelWorkflow\Domain\Execution\ValueObjects\ExecutionContext;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;
use Symfony\Component\Uid\Uuid;

it('holds the data required by a node handler', function (): void {
    $instanceId = PublicId::fromString((string) Uuid::v7());
    $tokenId = PublicId::fromString((string) Uuid::v7());
    $claimId = PublicId::fromString((string) Uuid::v7());
    $executionId = PublicId::fromString((string) Uuid::v7());

    $node = new WorkflowNode(
        PublicId::fromString((string) Uuid::v7()),
        new NodeType('custom.task'),
        ['action' => 'review_application'],
    );

    $context = new ExecutionContext(
        version: 2,
        data: ['application_id' => 'APP-1001'],
    );

    $input = new ExecutionInput(
        workflowInstanceId: $instanceId,
        tokenId: $tokenId,
        claimId: $claimId,
        nodeExecutionId: $executionId,
        node: $node,
        context: $context,
    );

    expect($input->workflowInstanceId()->equals($instanceId))->toBeTrue()
        ->and($input->tokenId()->equals($tokenId))->toBeTrue()
        ->and($input->claimId()->equals($claimId))->toBeTrue()
        ->and($input->nodeExecutionId()->equals($executionId))->toBeTrue()
        ->and($input->node())->toBe($node)
        ->and($input->context())->toBe($context);
});
