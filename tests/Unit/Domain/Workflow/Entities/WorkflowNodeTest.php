<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\ResubmissionAssignment;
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

it('lets any assignee decide unless an approval rule is configured', function (): void {
    $id = PublicId::fromString('019a0000-0000-7000-8000-000000000001');
    $single = new WorkflowNode($id, NodeType::humanTask(), ['outcomes' => ['approved']]);
    $committee = new WorkflowNode($id, NodeType::humanTask(), ['outcomes' => ['approved'], 'approval' => ['strategy' => 'all', 'outcome' => 'approved']]);

    expect($single->approval()->isMultiApproval())->toBeFalse()
        ->and($single->resubmissionAssignment())->toBe(ResubmissionAssignment::PreviousAssignee)
        ->and($committee->approval()->isMultiApproval())->toBeTrue()
        ->and($committee->resubmissionAssignment())->toBe(ResubmissionAssignment::NodeAssignment);
});

it('returns the configured human-task title', function (array $configuration, ?string $expected): void {
    $node = new WorkflowNode(PublicId::fromString('019a0000-0000-7000-8000-000000000001'), NodeType::humanTask(), $configuration);

    expect($node->title())->toBe($expected);
})->with([
    'configured' => [['title' => 'Clerk review'], 'Clerk review'],
    'missing' => [[], null],
    'blank' => [['title' => '  '], null],
    'not a string' => [['title' => 5], null],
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

it('reads its assignment configuration', function (): void {
    $node = new WorkflowNode(createWorkflowNodeId(), NodeType::humanTask(), [
        'assignees' => [['type' => 'role', 'id' => 'clerk'], ['type' => 'user', 'id' => 'user:42']],
        'resubmission_assignment' => 'specific_assignee',
        'specific_assignee' => ['type' => 'user', 'id' => 'director:1'],
    ]);

    expect(array_map(fn ($target): string => $target->type().':'.$target->id(), $node->assignees()))
        ->toBe(['role:clerk', 'user:user:42'])
        ->and($node->resubmissionAssignment())->toBe(ResubmissionAssignment::SpecificAssignee)
        ->and($node->specificAssignee()->id())->toBe('director:1');
});

it('resubmits to the previous assignee by default', function (): void {
    $node = new WorkflowNode(createWorkflowNodeId(), NodeType::humanTask(), []);

    expect($node->assignees())->toBe([])
        ->and($node->resubmissionAssignment())->toBe(ResubmissionAssignment::PreviousAssignee);
});

it('rejects malformed assignment configuration', function (array $configuration, string $method, string $message): void {
    $node = new WorkflowNode(createWorkflowNodeId(), NodeType::humanTask(), $configuration);

    expect(fn () => $node->{$method}())->toThrow(DomainException::class, $message);
})->with([
    'assignees not a list' => [['assignees' => ['type' => 'role', 'id' => 'clerk']], 'assignees', 'Human task assignees must be a list.'],
    'malformed assignee' => [['assignees' => [['type' => 'role']]], 'assignees', 'An assignment target must contain a type and an id.'],
    'unknown policy' => [['resubmission_assignment' => 'anyone'], 'resubmissionAssignment', 'A human task has an unknown resubmission assignment policy.'],
    'missing specific assignee' => [[], 'specificAssignee', 'An assignment target must contain a type and an id.'],
]);

it('reads its separation of duties, excluding nobody by default', function (): void {
    $id = PublicId::fromString('019a0000-0000-7000-8000-000000000960');
    $earlier = '019a0000-0000-7000-8000-000000000961';

    $none = (new WorkflowNode($id, NodeType::humanTask(), []))->separationOfDuties();
    $rules = (new WorkflowNode($id, NodeType::humanTask(), [
        'separation_of_duties' => ['exclude_starter' => true, 'exclude_deciders_of' => [$earlier]],
    ]))->separationOfDuties();

    expect($none->excludeStarter())->toBeFalse()
        ->and($none->excludeDecidersOf())->toBe([])
        ->and($rules->excludeStarter())->toBeTrue()
        ->and($rules->excludeDecidersOf()[0]->toString())->toBe($earlier);
});
