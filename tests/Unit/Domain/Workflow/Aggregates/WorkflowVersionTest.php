<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowVersionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Services\GraphValidator;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\GraphValidationResult;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;

function createTestWorkflowNode(
    string $id,
    array $configuration = [],
): WorkflowNode {
    return new WorkflowNode(
        PublicId::fromString($id),
        NodeType::humanTask(),
        $configuration,
    );
}

function createTestWorkflowVersionTransition(
    string $id,
    string $sourceNodeId,
    string $targetNodeId,
    TransitionType $type = TransitionType::Exclusive,
    array $configuration = [],
): WorkflowTransition {
    return new WorkflowTransition(
        PublicId::fromString($id),
        PublicId::fromString($sourceNodeId),
        PublicId::fromString($targetNodeId),
        $type,
        $configuration,
    );
}

function addValidTestWorkflowGraph(
    WorkflowVersion $version,
): void {
    $start = new WorkflowNode(
        PublicId::fromString(
            '01933b5e-7b00-7000-8000-000000000020',
        ),
        NodeType::start(),
        [],
    );

    $end = new WorkflowNode(
        PublicId::fromString(
            '01933b5e-7b00-7000-8000-000000000021',
        ),
        NodeType::end(),
        [],
    );

    $version->addNode($start);
    $version->addNode($end);

    $version->addTransition(
        new WorkflowTransition(
            PublicId::fromString(
                '01933b5e-7b00-7000-8000-000000000022',
            ),
            $start->id(),
            $end->id(),
            TransitionType::Exclusive,
            [],
        ),
    );
}

function validateTestWorkflowVersion(
    WorkflowVersion $version,
): GraphValidationResult {
    return (new GraphValidator)->validate($version);
}

beforeEach(function (): void {
    $this->versionId = PublicId::fromString(
        '01933b5e-7b00-7000-8000-000000000010',
    );

    $this->definitionId = PublicId::fromString(
        '01933b5e-7b00-7000-8000-000000000011',
    );
});

it('creates a workflow version in draft state', function (): void {
    $version = new WorkflowVersion(
        $this->versionId,
        $this->definitionId,
    );

    expect($version->id()->equals($this->versionId))->toBeTrue()
        ->and($version->workflowDefinitionId()->equals($this->definitionId))->toBeTrue()
        ->and($version->status())->toBe(WorkflowVersionStatus::Draft);
});

it('publishes a draft workflow version', function (): void {
    $version = new WorkflowVersion(
        $this->versionId,
        $this->definitionId,
    );

    addValidTestWorkflowGraph($version);

    $version->publish(validateTestWorkflowVersion($version));

    expect($version->status())->toBe(WorkflowVersionStatus::Published);
});

it('retires a published workflow version', function (): void {
    $version = new WorkflowVersion(
        $this->versionId,
        $this->definitionId,
    );

    addValidTestWorkflowGraph($version);

    $version->publish(validateTestWorkflowVersion($version));
    $version->retire();

    expect($version->status())->toBe(WorkflowVersionStatus::Retired);
});

it('does not allow a draft to be retired directly', function (): void {
    $version = new WorkflowVersion(
        $this->versionId,
        $this->definitionId,
    );

    expect(fn () => $version->retire())
        ->toThrow(DomainException::class);
});

it('does not allow a published version to be published again', function (): void {
    $version = new WorkflowVersion(
        $this->versionId,
        $this->definitionId,
    );

    addValidTestWorkflowGraph($version);

    $version->publish(validateTestWorkflowVersion($version));

    expect(fn () => $version->publish(validateTestWorkflowVersion($version)))
        ->toThrow(DomainException::class);
});

it('does not allow a retired version to be published again', function (): void {
    $version = new WorkflowVersion(
        $this->versionId,
        $this->definitionId,
    );

    addValidTestWorkflowGraph($version);

    $version->publish(validateTestWorkflowVersion($version));
    $version->retire();

    expect(fn () => $version->publish(validateTestWorkflowVersion($version)))
        ->toThrow(DomainException::class);
});

it('does not allow a retired version to be retired again', function (): void {
    $version = new WorkflowVersion(
        $this->versionId,
        $this->definitionId,
    );

    addValidTestWorkflowGraph($version);

    $version->publish(validateTestWorkflowVersion($version));
    $version->retire();

    expect(fn () => $version->retire())
        ->toThrow(DomainException::class);
});

it('reconstitutes a draft workflow version', function (): void {
    $version = WorkflowVersion::reconstitute(
        $this->versionId,
        $this->definitionId,
        WorkflowVersionStatus::Draft,
    );

    expect($version->id()->equals($this->versionId))->toBeTrue()
        ->and($version->workflowDefinitionId()->equals($this->definitionId))->toBeTrue()
        ->and($version->status())->toBe(WorkflowVersionStatus::Draft);
});

it('reconstitutes a published workflow version without changing its status', function (): void {
    $version = WorkflowVersion::reconstitute(
        $this->versionId,
        $this->definitionId,
        WorkflowVersionStatus::Published,
    );

    expect($version->id()->equals($this->versionId))->toBeTrue()
        ->and($version->workflowDefinitionId()->equals($this->definitionId))->toBeTrue()
        ->and($version->status())->toBe(WorkflowVersionStatus::Published);
});

it('reconstitutes a retired workflow version without reactivating it', function (): void {
    $version = WorkflowVersion::reconstitute(
        $this->versionId,
        $this->definitionId,
        WorkflowVersionStatus::Retired,
    );

    expect($version->id()->equals($this->versionId))->toBeTrue()
        ->and($version->workflowDefinitionId()->equals($this->definitionId))->toBeTrue()
        ->and($version->status())->toBe(WorkflowVersionStatus::Retired);
});

it('adds a node to a draft workflow version', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    $node = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000012',
    );

    $version->addNode($node);

    expect($version->node($node->id()))->toBe($node)
        ->and($version->nodes())->toHaveCount(1);
});

it('rejects duplicate node identifiers', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    $node = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000012',
    );

    $version->addNode($node);

    expect(fn () => $version->addNode($node))
        ->toThrow(DomainException::class);
});

it('replaces an existing node while preserving its identity', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    $node = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000012',
        ['approval_mode' => 'any'],
    );

    $replacement = $node->withConfiguration([
        'approval_mode' => 'all',
    ]);

    $version->addNode($node);
    $version->replaceNode($replacement);

    expect($version->node($node->id())->configuration())
        ->toBe(['approval_mode' => 'all'])
        ->and($version->nodes())->toHaveCount(1);
});

it('rejects replacing a node that does not exist', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    $node = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000012',
    );

    expect(fn () => $version->replaceNode($node))
        ->toThrow(DomainException::class);
});

it('removes an existing node', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    $node = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000012',
    );

    $version->addNode($node);
    $version->removeNode($node->id());

    expect($version->node($node->id()))->toBeNull()
        ->and($version->nodes())->toBe([]);
});

it('rejects removing a node that does not exist', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    $nodeId = PublicId::fromString(
        '01933b5e-7b00-7000-8000-000000000012',
    );

    expect(fn () => $version->removeNode($nodeId))
        ->toThrow(DomainException::class);
});

it('returns null when a node cannot be found', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    $nodeId = PublicId::fromString(
        '01933b5e-7b00-7000-8000-000000000012',
    );

    expect($version->node($nodeId))->toBeNull();
});

it('returns all nodes without exposing its internal collection', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    $node = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000012',
    );

    $version->addNode($node);

    $nodes = $version->nodes();
    $nodes = [];

    expect($version->nodes())->toHaveCount(1);
});

it('does not allow adding nodes after publication', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    addValidTestWorkflowGraph($version);
    $version->publish(validateTestWorkflowVersion($version));

    $node = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000012',
    );

    expect(fn () => $version->addNode($node))
        ->toThrow(DomainException::class);
});

it('does not allow replacing nodes after publication', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    addValidTestWorkflowGraph($version);
    $version->publish(validateTestWorkflowVersion($version));

    $startNode = new WorkflowNode(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000020'),
        NodeType::start(),
        ['approval_mode' => 'all'],
    );

    expect(fn () => $version->replaceNode($startNode))
        ->toThrow(DomainException::class);
});

it('does not allow removing nodes after publication', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    addValidTestWorkflowGraph($version);
    $version->publish(validateTestWorkflowVersion($version));

    $startNodeId = PublicId::fromString(
        '01933b5e-7b00-7000-8000-000000000020',
    );

    expect(fn () => $version->removeNode($startNodeId))
        ->toThrow(DomainException::class);
});

it('reconstitutes a workflow version with its existing nodes', function (): void {
    $firstNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000012',
        ['approval_mode' => 'any'],
    );

    $secondNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000013',
        ['approval_mode' => 'all'],
    );

    $version = WorkflowVersion::reconstitute(
        $this->versionId,
        $this->definitionId,
        WorkflowVersionStatus::Draft,
        [$firstNode, $secondNode],
    );

    expect($version->nodes())->toHaveCount(2)
        ->and($version->node($firstNode->id()))->toBe($firstNode)
        ->and($version->node($secondNode->id()))->toBe($secondNode);
});

it('rejects duplicate node identifiers during reconstitution', function (): void {
    $firstNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000012',
    );

    $duplicateNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000012',
        ['approval_mode' => 'all'],
    );

    WorkflowVersion::reconstitute(
        $this->versionId,
        $this->definitionId,
        WorkflowVersionStatus::Published,
        [$firstNode, $duplicateNode],
    );
})->throws(DomainException::class);

it('rejects invalid node objects during reconstitution', function (): void {
    WorkflowVersion::reconstitute(
        $this->versionId,
        $this->definitionId,
        WorkflowVersionStatus::Draft,
        [new stdClass],
    );
})->throws(InvalidArgumentException::class);

it('adds a transition between existing nodes in a draft workflow version', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    $sourceNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000012',
    );

    $targetNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000013',
    );

    $transition = createTestWorkflowVersionTransition(
        '01933b5e-7b00-7000-8000-000000000014',
        $sourceNode->id()->toString(),
        $targetNode->id()->toString(),
    );

    $version->addNode($sourceNode);
    $version->addNode($targetNode);
    $version->addTransition($transition);

    expect($version->transition($transition->id()))->toBe($transition)
        ->and($version->transitions())->toHaveCount(1);
});

it('rejects duplicate transition identifiers', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    $sourceNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000012',
    );

    $targetNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000013',
    );

    $version->addNode($sourceNode);
    $version->addNode($targetNode);

    $transition = createTestWorkflowVersionTransition(
        '01933b5e-7b00-7000-8000-000000000014',
        $sourceNode->id()->toString(),
        $targetNode->id()->toString(),
    );

    $version->addTransition($transition);

    expect(fn () => $version->addTransition($transition))
        ->toThrow(DomainException::class);
});

it('rejects a transition whose source node does not exist', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    $targetNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000013',
    );

    $version->addNode($targetNode);

    $transition = createTestWorkflowVersionTransition(
        '01933b5e-7b00-7000-8000-000000000014',
        '01933b5e-7b00-7000-8000-000000000012',
        $targetNode->id()->toString(),
    );

    expect(fn () => $version->addTransition($transition))
        ->toThrow(DomainException::class);
});

it('rejects a transition whose target node does not exist', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    $sourceNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000012',
    );

    $version->addNode($sourceNode);

    $transition = createTestWorkflowVersionTransition(
        '01933b5e-7b00-7000-8000-000000000014',
        $sourceNode->id()->toString(),
        '01933b5e-7b00-7000-8000-000000000013',
    );

    expect(fn () => $version->addTransition($transition))
        ->toThrow(DomainException::class);
});

it('rejects removing a node referenced by a transition', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    $sourceNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000012',
    );

    $targetNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000013',
    );

    $version->addNode($sourceNode);
    $version->addNode($targetNode);

    $transition = createTestWorkflowVersionTransition(
        '01933b5e-7b00-7000-8000-000000000014',
        $sourceNode->id()->toString(),
        $targetNode->id()->toString(),
    );

    $version->addTransition($transition);

    expect(fn () => $version->removeNode($sourceNode->id()))
        ->toThrow(DomainException::class);
});

it('removes an existing transition', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    $sourceNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000012',
    );

    $targetNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000013',
    );

    $version->addNode($sourceNode);
    $version->addNode($targetNode);

    $transition = createTestWorkflowVersionTransition(
        '01933b5e-7b00-7000-8000-000000000014',
        $sourceNode->id()->toString(),
        $targetNode->id()->toString(),
    );

    $version->addTransition($transition);
    $version->removeTransition($transition->id());

    expect($version->transition($transition->id()))->toBeNull()
        ->and($version->transitions())->toBe([]);
});

it('rejects removing a transition that does not exist', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    $transitionId = PublicId::fromString(
        '01933b5e-7b00-7000-8000-000000000014',
    );

    expect(fn () => $version->removeTransition($transitionId))
        ->toThrow(DomainException::class);
});

it('replaces an existing transition while preserving its identity', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    $sourceNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000012',
    );

    $targetNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000013',
    );

    $version->addNode($sourceNode);
    $version->addNode($targetNode);

    $transition = createTestWorkflowVersionTransition(
        '01933b5e-7b00-7000-8000-000000000014',
        $sourceNode->id()->toString(),
        $targetNode->id()->toString(),
        TransitionType::Exclusive,
        ['priority' => 10],
    );

    $replacement = createTestWorkflowVersionTransition(
        $transition->id()->toString(),
        $sourceNode->id()->toString(),
        $targetNode->id()->toString(),
        TransitionType::Inclusive,
        ['priority' => 20],
    );

    $version->addTransition($transition);
    $version->replaceTransition($replacement);

    expect($version->transition($transition->id())->type())
        ->toBe(TransitionType::Inclusive)
        ->and($version->transition($transition->id())->configuration())
        ->toBe(['priority' => 20])
        ->and($version->transitions())->toHaveCount(1);
});

it('rejects replacing a transition that does not exist', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    $sourceNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000012',
    );

    $targetNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000013',
    );

    $version->addNode($sourceNode);
    $version->addNode($targetNode);

    $transition = createTestWorkflowVersionTransition(
        '01933b5e-7b00-7000-8000-000000000014',
        $sourceNode->id()->toString(),
        $targetNode->id()->toString(),
    );

    expect(fn () => $version->replaceTransition($transition))
        ->toThrow(DomainException::class);
});

it('rejects replacing a transition with a missing source node', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    $sourceNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000012',
    );

    $targetNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000013',
    );

    $version->addNode($sourceNode);
    $version->addNode($targetNode);

    $transition = createTestWorkflowVersionTransition(
        '01933b5e-7b00-7000-8000-000000000014',
        $sourceNode->id()->toString(),
        $targetNode->id()->toString(),
    );

    $version->addTransition($transition);

    $replacement = createTestWorkflowVersionTransition(
        $transition->id()->toString(),
        '01933b5e-7b00-7000-8000-000000000015',
        $targetNode->id()->toString(),
    );

    expect(fn () => $version->replaceTransition($replacement))
        ->toThrow(DomainException::class);
});

it('rejects replacing a transition with a missing target node', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    $sourceNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000012',
    );

    $targetNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000013',
    );

    $version->addNode($sourceNode);
    $version->addNode($targetNode);

    $transition = createTestWorkflowVersionTransition(
        '01933b5e-7b00-7000-8000-000000000014',
        $sourceNode->id()->toString(),
        $targetNode->id()->toString(),
    );

    $version->addTransition($transition);

    $replacement = createTestWorkflowVersionTransition(
        $transition->id()->toString(),
        $sourceNode->id()->toString(),
        '01933b5e-7b00-7000-8000-000000000015',
    );

    expect(fn () => $version->replaceTransition($replacement))
        ->toThrow(DomainException::class);
});

it('does not allow adding transitions after publication', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    addValidTestWorkflowGraph($version);
    $version->publish(validateTestWorkflowVersion($version));

    $transition = createTestWorkflowVersionTransition(
        '01933b5e-7b00-7000-8000-000000000023',
        '01933b5e-7b00-7000-8000-000000000020',
        '01933b5e-7b00-7000-8000-000000000021',
    );

    expect(fn () => $version->addTransition($transition))
        ->toThrow(DomainException::class);
});

it('does not allow replacing transitions after publication', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    addValidTestWorkflowGraph($version);
    $version->publish(validateTestWorkflowVersion($version));

    $replacement = createTestWorkflowVersionTransition(
        '01933b5e-7b00-7000-8000-000000000022',
        '01933b5e-7b00-7000-8000-000000000020',
        '01933b5e-7b00-7000-8000-000000000021',
        TransitionType::Inclusive,
    );

    expect(fn () => $version->replaceTransition($replacement))
        ->toThrow(DomainException::class);
});

it('does not allow removing transitions after publication', function (): void {
    $version = new WorkflowVersion($this->versionId, $this->definitionId);

    addValidTestWorkflowGraph($version);
    $version->publish(validateTestWorkflowVersion($version));

    $transitionId = PublicId::fromString(
        '01933b5e-7b00-7000-8000-000000000022',
    );

    expect(fn () => $version->removeTransition($transitionId))
        ->toThrow(DomainException::class);
});

it('reconstitutes a workflow version with its existing transitions', function (): void {
    $firstNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000012',
    );

    $secondNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000013',
    );

    $transition = createTestWorkflowVersionTransition(
        '01933b5e-7b00-7000-8000-000000000014',
        $firstNode->id()->toString(),
        $secondNode->id()->toString(),
    );

    $version = WorkflowVersion::reconstitute(
        $this->versionId,
        $this->definitionId,
        WorkflowVersionStatus::Published,
        [$firstNode, $secondNode],
        [$transition],
    );

    expect($version->nodes())->toHaveCount(2)
        ->and($version->transitions())->toHaveCount(1)
        ->and($version->transition($transition->id()))->toBe($transition)
        ->and($version->status())->toBe(WorkflowVersionStatus::Published);
});

it('rejects duplicate transition identifiers during reconstitution', function () {
    $sourceNode = createTestWorkflowNode(
        '019a0000-0000-7000-8000-000000000001',
    );

    $targetNode = createTestWorkflowNode(
        '019a0000-0000-7000-8000-000000000002',
    );

    $firstTransition = createTestWorkflowVersionTransition(
        '019a0000-0000-7000-8000-000000000003',
        $sourceNode->id()->toString(),
        $targetNode->id()->toString(),
    );

    $duplicateTransition = createTestWorkflowVersionTransition(
        '019a0000-0000-7000-8000-000000000003',
        $targetNode->id()->toString(),
        $sourceNode->id()->toString(),
    );

    expect(fn () => WorkflowVersion::reconstitute(
        PublicId::fromString('019a0000-0000-7000-8000-000000000004'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000005'),
        WorkflowVersionStatus::Draft,
        [$sourceNode, $targetNode],
        [$firstTransition, $duplicateTransition],
    ))->toThrow(DomainException::class);
});

it('rejects invalid transition objects during reconstitution', function () {
    expect(fn () => WorkflowVersion::reconstitute(
        PublicId::fromString('019a0000-0000-7000-8000-000000000004'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000005'),
        WorkflowVersionStatus::Draft,
        [],
        [new stdClass],
    ))->toThrow(InvalidArgumentException::class);
});

it('rejects a restored transition whose source node does not exist', function () {
    $targetNode = createTestWorkflowNode(
        '019a0000-0000-7000-8000-000000000002',
    );

    $transition = createTestWorkflowVersionTransition(
        '019a0000-0000-7000-8000-000000000003',
        '019a0000-0000-7000-8000-000000000001',
        $targetNode->id()->toString(),
    );

    expect(fn () => WorkflowVersion::reconstitute(
        PublicId::fromString('019a0000-0000-7000-8000-000000000004'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000005'),
        WorkflowVersionStatus::Draft,
        [$targetNode],
        [$transition],
    ))->toThrow(DomainException::class);
});

it('rejects a restored transition whose target node does not exist', function () {
    $sourceNode = createTestWorkflowNode(
        '019a0000-0000-7000-8000-000000000001',
    );

    $transition = createTestWorkflowVersionTransition(
        '019a0000-0000-7000-8000-000000000003',
        $sourceNode->id()->toString(),
        '019a0000-0000-7000-8000-000000000002',
    );

    expect(fn () => WorkflowVersion::reconstitute(
        PublicId::fromString('019a0000-0000-7000-8000-000000000004'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000005'),
        WorkflowVersionStatus::Draft,
        [$sourceNode],
        [$transition],
    ))->toThrow(DomainException::class);
});

it('returns null when looking up a transition that does not exist', function () {
    $version = new WorkflowVersion(
        PublicId::fromString('019a0000-0000-7000-8000-000000000004'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000005'),
    );

    expect($version->transition(
        PublicId::fromString('019a0000-0000-7000-8000-000000000003'),
    ))->toBeNull();
});

it('does not expose its internal transition collection', function () {
    $sourceNode = createTestWorkflowNode(
        '019a0000-0000-7000-8000-000000000001',
    );

    $targetNode = createTestWorkflowNode(
        '019a0000-0000-7000-8000-000000000002',
    );

    $transition = createTestWorkflowVersionTransition(
        '019a0000-0000-7000-8000-000000000003',
        $sourceNode->id()->toString(),
        $targetNode->id()->toString(),
    );

    $version = new WorkflowVersion(
        PublicId::fromString('019a0000-0000-7000-8000-000000000004'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000005'),
    );

    $version->addNode($sourceNode);
    $version->addNode($targetNode);
    $version->addTransition($transition);

    $transitions = $version->transitions();
    $transitions[] = createTestWorkflowVersionTransition(
        '019a0000-0000-7000-8000-000000000006',
        $sourceNode->id()->toString(),
        $targetNode->id()->toString(),
    );

    expect($version->transitions())->toHaveCount(1);
});

it('does not allow removing transitions from a retired workflow version', function () {
    $sourceNode = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000001'),
        NodeType::start(),
        [],
    );

    $targetNode = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000002'),
        NodeType::end(),
        [],
    );

    $transition = createTestWorkflowVersionTransition(
        '019a0000-0000-7000-8000-000000000003',
        $sourceNode->id()->toString(),
        $targetNode->id()->toString(),
    );

    $version = new WorkflowVersion(
        PublicId::fromString('019a0000-0000-7000-8000-000000000004'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000005'),
    );

    $version->addNode($sourceNode);
    $version->addNode($targetNode);
    $version->addTransition($transition);
    $version->publish(validateTestWorkflowVersion($version));
    $version->retire();

    expect(fn () => $version->removeTransition($transition->id()))
        ->toThrow(DomainException::class);
});

it('does not allow replacing transitions in a retired workflow version', function () {
    $sourceNode = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000001'),
        NodeType::start(),
        [],
    );

    $targetNode = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000002'),
        NodeType::end(),
        [],
    );

    $transition = createTestWorkflowVersionTransition(
        '019a0000-0000-7000-8000-000000000003',
        $sourceNode->id()->toString(),
        $targetNode->id()->toString(),
    );

    $replacement = createTestWorkflowVersionTransition(
        $transition->id()->toString(),
        $targetNode->id()->toString(),
        $sourceNode->id()->toString(),
    );

    $version = new WorkflowVersion(
        PublicId::fromString('019a0000-0000-7000-8000-000000000004'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000005'),
    );

    $version->addNode($sourceNode);
    $version->addNode($targetNode);
    $version->addTransition($transition);
    $version->publish(validateTestWorkflowVersion($version));
    $version->retire();

    expect(fn () => $version->replaceTransition($replacement))
        ->toThrow(DomainException::class);
});

it('rejects publication when the graph changes after validation', function (): void {
    $version = new WorkflowVersion(
        $this->versionId,
        $this->definitionId,
    );

    addValidTestWorkflowGraph($version);

    $validationResult = validateTestWorkflowVersion($version);

    $reviewNode = createTestWorkflowNode(
        '01933b5e-7b00-7000-8000-000000000023',
    );

    $version->addNode($reviewNode);

    expect(fn () => $version->publish($validationResult))
        ->toThrow(DomainException::class);
});

it('rejects validation evidence belonging to another workflow version', function (): void {
    $originalVersion = new WorkflowVersion(
        $this->versionId,
        $this->definitionId,
    );

    $otherVersion = new WorkflowVersion(
        PublicId::fromString(
            '01933b5e-7b00-7000-8000-000000000020',
        ),
        $this->definitionId,
    );

    addValidTestWorkflowGraph($originalVersion);
    addValidTestWorkflowGraph($otherVersion);

    $validationResult = validateTestWorkflowVersion($originalVersion);

    expect(fn () => $otherVersion->publish($validationResult))
        ->toThrow(DomainException::class);
});

it('starts a new workflow version at revision zero', function (): void {
    $version = new WorkflowVersion(
        $this->versionId,
        $this->definitionId,
    );

    expect($version->revision())->toBe(0);
});

it('restores the revision when reconstituting a workflow version', function (): void {
    $version = WorkflowVersion::reconstitute(
        $this->versionId,
        $this->definitionId,
        WorkflowVersionStatus::Draft,
        revision: 5,
    );

    expect($version->revision())->toBe(5);
});

it('rejects a negative revision during reconstitution', function (): void {
    expect(fn () => WorkflowVersion::reconstitute(
        $this->versionId,
        $this->definitionId,
        WorkflowVersionStatus::Draft,
        revision: -1,
    ))->toThrow(
        InvalidArgumentException::class,
        'A workflow version revision cannot be negative.',
    );
});

it('replaces the whole graph of a draft', function (): void {
    $version = new WorkflowVersion(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000500'),
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000501'),
    );
    $version->addNode(createTestWorkflowNode('01933b5e-7b00-7000-8000-000000000502'));

    $version->replaceGraph(
        [
            createTestWorkflowNode('01933b5e-7b00-7000-8000-000000000503'),
            createTestWorkflowNode('01933b5e-7b00-7000-8000-000000000504'),
        ],
        [
            createTestWorkflowVersionTransition(
                '01933b5e-7b00-7000-8000-000000000505',
                '01933b5e-7b00-7000-8000-000000000503',
                '01933b5e-7b00-7000-8000-000000000504',
            ),
        ],
    );

    expect(array_map(fn (WorkflowNode $node): string => $node->id()->toString(), $version->nodes()))->toBe([
        '01933b5e-7b00-7000-8000-000000000503',
        '01933b5e-7b00-7000-8000-000000000504',
    ])->and($version->transitions())->toHaveCount(1);
});

it('rejects a replacement graph whose transition points to a missing node', function (): void {
    $version = new WorkflowVersion(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000510'),
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000511'),
    );
    $node = createTestWorkflowNode('01933b5e-7b00-7000-8000-000000000512');
    $version->addNode($node);

    expect(fn () => $version->replaceGraph(
        [createTestWorkflowNode('01933b5e-7b00-7000-8000-000000000513')],
        [createTestWorkflowVersionTransition(
            '01933b5e-7b00-7000-8000-000000000514',
            '01933b5e-7b00-7000-8000-000000000513',
            '01933b5e-7b00-7000-8000-000000000599',
        )],
    ))->toThrow(DomainException::class, 'The transition target node does not exist in this workflow version.')
        ->and($version->nodes())->toBe([$node]);
});

it('does not replace the graph of a published version', function (): void {
    $version = WorkflowVersion::reconstitute(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000520'),
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000521'),
        WorkflowVersionStatus::Published,
    );

    expect(fn () => $version->replaceGraph([], []))
        ->toThrow(DomainException::class, 'A workflow version can only be modified while it is a draft.');
});

it('has no number until it is stored and keeps a restored number', function (): void {
    $new = new WorkflowVersion(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000530'),
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000531'),
    );

    $restored = WorkflowVersion::reconstitute(
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000532'),
        PublicId::fromString('01933b5e-7b00-7000-8000-000000000531'),
        WorkflowVersionStatus::Draft,
        number: 3,
    );

    expect($new->number())->toBeNull()
        ->and($restored->number())->toBe(3);
});
