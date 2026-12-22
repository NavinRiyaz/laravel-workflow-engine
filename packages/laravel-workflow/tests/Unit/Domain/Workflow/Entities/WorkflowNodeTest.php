<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;

function createWorkflowNodeId(): PublicId
{
    return PublicId::fromString(
        '019a0000-0000-7000-8000-000000000001'
    );
}

it('creates a workflow node with its identity, type and configuration', function (): void {
    $id = createWorkflowNodeId();
    $type = NodeType::humanTask();
    $configuration = [
        'approval_mode' => 'all',
        'minimum_approvals' => 2,
    ];

    $node = new WorkflowNode($id, $type, $configuration);

    expect($node->id()->equals($id))->toBeTrue()
        ->and($node->type()->equals($type))->toBeTrue()
        ->and($node->configuration())->toBe($configuration);
});

it('creates a node with empty configuration', function (): void {
    $node = new WorkflowNode(
        createWorkflowNodeId(),
        NodeType::humanTask(),
        [],
    );

    expect($node->configuration())->toBe([]);
});

it('preserves nested configuration values', function (): void {
    $configuration = [
        'rules' => [
            ['field' => 'status', 'operator' => 'equals', 'value' => 'approved'],
        ],
        'metadata' => [
            'description' => 'Initial review',
        ],
    ];

    $node = new WorkflowNode(
        createWorkflowNodeId(),
        NodeType::humanTask(),
        $configuration,
    );

    expect($node->configuration())->toBe($configuration);
});

it('rejects numeric keys in the top-level configuration', function (): void {
    new WorkflowNode(
        createWorkflowNodeId(),
        NodeType::humanTask(),
        ['invalid-list-entry'],
    );
})->throws(InvalidArgumentException::class);

it('creates a replacement node with updated configuration and the same identity', function (): void {
    $id = createWorkflowNodeId();
    $type = NodeType::humanTask();

    $node = new WorkflowNode($id, $type, [
        'approval_mode' => 'any',
    ]);

    $updatedNode = $node->withConfiguration([
        'approval_mode' => 'all',
    ]);

    expect($updatedNode)->not->toBe($node)
        ->and($updatedNode->id()->equals($id))->toBeTrue()
        ->and($updatedNode->type()->equals($type))->toBeTrue()
        ->and($updatedNode->configuration())->toBe([
            'approval_mode' => 'all',
        ])
        ->and($node->configuration())->toBe([
            'approval_mode' => 'any',
        ]);
});

it('rejects invalid replacement configuration', function (): void {
    $node = new WorkflowNode(
        createWorkflowNodeId(),
        NodeType::humanTask(),
        [],
    );

    $node->withConfiguration(['invalid-list-entry']);
})->throws(InvalidArgumentException::class);

it('returns the configured action identifier', function (): void {
    $node = new WorkflowNode(
        createWorkflowNodeId(),
        NodeType::action(),
        ['action' => 'documents.generate'],
    );

    expect($node->action())->toBe('documents.generate');
});

it('returns no action identifier when none is configured', function (array $configuration): void {
    $node = new WorkflowNode(
        createWorkflowNodeId(),
        NodeType::action(),
        $configuration,
    );

    expect($node->action())->toBeNull();
})->with([
    'missing' => [[]],
    'empty string' => [['action' => '']],
    'not a string' => [['action' => ['documents.generate']]],
]);

it('returns the configured human-task outcomes', function (array $configuration, array $expected): void {
    $node = new WorkflowNode(
        createWorkflowNodeId(),
        NodeType::humanTask(),
        $configuration,
    );

    expect($node->outcomes())->toBe($expected);
})->with([
    'configured' => [['outcomes' => ['approved', 'rejected']], ['approved', 'rejected']],
    'missing' => [[], []],
    'not a list' => [['outcomes' => ['a' => 'approved']], []],
    'contains a non-string' => [['outcomes' => ['approved', 1]], []],
]);
