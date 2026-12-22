<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowVersionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Services\GraphFingerprint;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;

function createFingerprintNode(
    string $id,
    string $type = 'core.human_task',
    array $configuration = [],
): WorkflowNode {
    return new WorkflowNode(
        PublicId::fromString($id),
        new NodeType($type),
        $configuration,
    );
}

function createFingerprintTransition(
    string $id,
    string $source,
    string $target,
    TransitionType $type = TransitionType::Exclusive,
    array $configuration = [],
): WorkflowTransition {
    return new WorkflowTransition(
        PublicId::fromString($id),
        PublicId::fromString($source),
        PublicId::fromString($target),
        $type,
        $configuration,
    );
}

/**
 * @param  list<WorkflowNode>  $nodes
 * @param  list<WorkflowTransition>  $transitions
 */
function createFingerprintVersion(
    array $nodes,
    array $transitions,
): WorkflowVersion {
    return WorkflowVersion::reconstitute(
        PublicId::fromString('019a0000-0000-7000-8000-000000000101'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000102'),
        WorkflowVersionStatus::Draft,
        $nodes,
        $transitions,
    );
}

function fingerprintFixture(): array
{
    $nodeA = createFingerprintNode(
        '019a0000-0000-7000-8000-000000000001',
        'core.human_task',
        ['role' => 'manager'],
    );

    $nodeB = createFingerprintNode(
        '019a0000-0000-7000-8000-000000000002',
        'core.human_task',
        ['required' => true],
    );

    $transition = createFingerprintTransition(
        '019a0000-0000-7000-8000-000000000003',
        $nodeA->id()->toString(),
        $nodeB->id()->toString(),
        TransitionType::Exclusive,
        ['condition' => 'approved'],
    );

    return [$nodeA, $nodeB, $transition];
}

it('generates a deterministic fingerprint for the same graph', function () {
    [$nodeA, $nodeB, $transition] = fingerprintFixture();

    $version = createFingerprintVersion(
        [$nodeA, $nodeB],
        [$transition],
    );

    $fingerprinter = new GraphFingerprint;

    expect($fingerprinter->generate($version))
        ->toBe($fingerprinter->generate($version));
});

it('generates the same fingerprint regardless of node insertion order', function () {
    [$nodeA, $nodeB, $transition] = fingerprintFixture();

    $first = createFingerprintVersion(
        [$nodeA, $nodeB],
        [$transition],
    );

    $second = createFingerprintVersion(
        [$nodeB, $nodeA],
        [$transition],
    );

    expect((new GraphFingerprint)->generate($first))
        ->toBe((new GraphFingerprint)->generate($second));
});

it('generates the same fingerprint regardless of transition insertion order', function () {
    [$nodeA, $nodeB] = fingerprintFixture();

    $nodeC = createFingerprintNode(
        '019a0000-0000-7000-8000-000000000004',
        'core.action',
    );

    $transitionA = createFingerprintTransition(
        '019a0000-0000-7000-8000-000000000005',
        $nodeA->id()->toString(),
        $nodeB->id()->toString(),
    );

    $transitionB = createFingerprintTransition(
        '019a0000-0000-7000-8000-000000000006',
        $nodeB->id()->toString(),
        $nodeC->id()->toString(),
    );

    $first = createFingerprintVersion(
        [$nodeA, $nodeB, $nodeC],
        [$transitionA, $transitionB],
    );

    $second = createFingerprintVersion(
        [$nodeA, $nodeB, $nodeC],
        [$transitionB, $transitionA],
    );

    expect((new GraphFingerprint)->generate($first))
        ->toBe((new GraphFingerprint)->generate($second));
});

it('changes the fingerprint when a node type changes', function () {
    [$nodeA, $nodeB, $transition] = fingerprintFixture();

    $original = createFingerprintVersion(
        [$nodeA, $nodeB],
        [$transition],
    );

    $changedNode = createFingerprintNode(
        $nodeA->id()->toString(),
        'core.action',
        ['role' => 'manager'],
    );

    $changed = createFingerprintVersion(
        [$changedNode, $nodeB],
        [$transition],
    );

    expect((new GraphFingerprint)->generate($original))
        ->not->toBe((new GraphFingerprint)->generate($changed));
});

it('changes the fingerprint when node configuration changes', function () {
    [$nodeA, $nodeB, $transition] = fingerprintFixture();

    $original = createFingerprintVersion(
        [$nodeA, $nodeB],
        [$transition],
    );

    $changedNode = createFingerprintNode(
        $nodeA->id()->toString(),
        'core.human_task',
        ['role' => 'director'],
    );

    $changed = createFingerprintVersion(
        [$changedNode, $nodeB],
        [$transition],
    );

    expect((new GraphFingerprint)->generate($original))
        ->not->toBe((new GraphFingerprint)->generate($changed));
});

it('changes the fingerprint when transition endpoints change', function () {
    [$nodeA, $nodeB, $transition] = fingerprintFixture();

    $nodeC = createFingerprintNode(
        '019a0000-0000-7000-8000-000000000004',
        'core.human_task',
    );

    $original = createFingerprintVersion(
        [$nodeA, $nodeB, $nodeC],
        [$transition],
    );

    $changedTransition = createFingerprintTransition(
        $transition->id()->toString(),
        $nodeA->id()->toString(),
        $nodeC->id()->toString(),
        TransitionType::Exclusive,
        ['condition' => 'approved'],
    );

    $changed = createFingerprintVersion(
        [$nodeA, $nodeB, $nodeC],
        [$changedTransition],
    );

    expect((new GraphFingerprint)->generate($original))
        ->not->toBe((new GraphFingerprint)->generate($changed));
});

it('changes the fingerprint when transition type changes', function () {
    [$nodeA, $nodeB, $transition] = fingerprintFixture();

    $original = createFingerprintVersion(
        [$nodeA, $nodeB],
        [$transition],
    );

    $changedTransition = createFingerprintTransition(
        $transition->id()->toString(),
        $nodeA->id()->toString(),
        $nodeB->id()->toString(),
        TransitionType::Parallel,
        ['condition' => 'approved'],
    );

    $changed = createFingerprintVersion(
        [$nodeA, $nodeB],
        [$changedTransition],
    );

    expect((new GraphFingerprint)->generate($original))
        ->not->toBe((new GraphFingerprint)->generate($changed));
});

it('changes the fingerprint when transition configuration changes', function () {
    [$nodeA, $nodeB, $transition] = fingerprintFixture();

    $original = createFingerprintVersion(
        [$nodeA, $nodeB],
        [$transition],
    );

    $changedTransition = createFingerprintTransition(
        $transition->id()->toString(),
        $nodeA->id()->toString(),
        $nodeB->id()->toString(),
        TransitionType::Exclusive,
        ['condition' => 'rejected'],
    );

    $changed = createFingerprintVersion(
        [$nodeA, $nodeB],
        [$changedTransition],
    );

    expect((new GraphFingerprint)->generate($original))
        ->not->toBe((new GraphFingerprint)->generate($changed));
});

it('changes the fingerprint when a node is added', function () {
    [$nodeA, $nodeB, $transition] = fingerprintFixture();

    $original = createFingerprintVersion(
        [$nodeA, $nodeB],
        [$transition],
    );

    $nodeC = createFingerprintNode(
        '019a0000-0000-7000-8000-000000000004',
        'core.action',
    );

    $changed = createFingerprintVersion(
        [$nodeA, $nodeB, $nodeC],
        [$transition],
    );

    expect((new GraphFingerprint)->generate($original))
        ->not->toBe((new GraphFingerprint)->generate($changed));
});

it('preserves configuration list ordering in the fingerprint', function () {
    [$nodeA, $nodeB, $transition] = fingerprintFixture();

    $firstNode = createFingerprintNode(
        $nodeA->id()->toString(),
        'core.human_task',
        ['steps' => ['review', 'approve']],
    );

    $secondNode = createFingerprintNode(
        $nodeA->id()->toString(),
        'core.human_task',
        ['steps' => ['approve', 'review']],
    );

    $first = createFingerprintVersion(
        [$firstNode, $nodeB],
        [$transition],
    );

    $second = createFingerprintVersion(
        [$secondNode, $nodeB],
        [$transition],
    );

    expect((new GraphFingerprint)->generate($first))
        ->not->toBe((new GraphFingerprint)->generate($second));
});

it('changes the fingerprint when a node ID changes', function () {
    [$nodeA, $nodeB, $transition] = fingerprintFixture();

    $original = createFingerprintVersion(
        [$nodeA, $nodeB],
        [$transition],
    );

    $changedNode = createFingerprintNode(
        '019a0000-0000-7000-8000-000000000099',
        'core.human_task',
        ['role' => 'manager'],
    );

    $changedTransition = createFingerprintTransition(
        $transition->id()->toString(),
        $changedNode->id()->toString(),
        $nodeB->id()->toString(),
        TransitionType::Exclusive,
        ['condition' => 'approved'],
    );

    $changed = createFingerprintVersion(
        [$changedNode, $nodeB],
        [$changedTransition],
    );

    expect((new GraphFingerprint)->generate($original))
        ->not->toBe((new GraphFingerprint)->generate($changed));
});

it('changes the fingerprint when a transition ID changes', function () {
    [$nodeA, $nodeB, $transition] = fingerprintFixture();

    $original = createFingerprintVersion(
        [$nodeA, $nodeB],
        [$transition],
    );

    $changedTransition = createFingerprintTransition(
        '019a0000-0000-7000-8000-000000000099',
        $nodeA->id()->toString(),
        $nodeB->id()->toString(),
        TransitionType::Exclusive,
        ['condition' => 'approved'],
    );

    $changed = createFingerprintVersion(
        [$nodeA, $nodeB],
        [$changedTransition],
    );

    expect((new GraphFingerprint)->generate($original))
        ->not->toBe((new GraphFingerprint)->generate($changed));
});

it('generates the same fingerprint regardless of associative configuration key order', function () {
    [$nodeA, $nodeB, $transition] = fingerprintFixture();

    $firstNode = createFingerprintNode(
        $nodeA->id()->toString(),
        'core.human_task',
        [
            'settings' => [
                'role' => 'manager',
                'priority' => 2,
            ],
        ],
    );

    $secondNode = createFingerprintNode(
        $nodeA->id()->toString(),
        'core.human_task',
        [
            'settings' => [
                'priority' => 2,
                'role' => 'manager',
            ],
        ],
    );

    $first = createFingerprintVersion(
        [$firstNode, $nodeB],
        [$transition],
    );

    $second = createFingerprintVersion(
        [$secondNode, $nodeB],
        [$transition],
    );

    expect((new GraphFingerprint)->generate($first))
        ->toBe((new GraphFingerprint)->generate($second));
});

it('generates the same fingerprint for independently constructed empty configurations', function () {
    [$nodeA, $nodeB, $transition] = fingerprintFixture();

    $first = createFingerprintVersion(
        [
            createFingerprintNode($nodeA->id()->toString()),
            createFingerprintNode($nodeB->id()->toString()),
        ],
        [
            createFingerprintTransition(
                $transition->id()->toString(),
                $nodeA->id()->toString(),
                $nodeB->id()->toString(),
            ),
        ],
    );

    $second = createFingerprintVersion(
        [
            createFingerprintNode($nodeA->id()->toString()),
            createFingerprintNode($nodeB->id()->toString()),
        ],
        [
            createFingerprintTransition(
                $transition->id()->toString(),
                $nodeA->id()->toString(),
                $nodeB->id()->toString(),
            ),
        ],
    );

    expect((new GraphFingerprint)->generate($first))
        ->toBe((new GraphFingerprint)->generate($second));
});
