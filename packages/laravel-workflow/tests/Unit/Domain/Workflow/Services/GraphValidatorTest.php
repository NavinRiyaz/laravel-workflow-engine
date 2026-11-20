<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowVersionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Services\GraphFingerprint;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Services\GraphValidator;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\GraphValidationResult;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;

it('rejects a workflow graph containing an arbitrary cycle', function () {
    $nodeA = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000001'),
        new NodeType('review'),
        [],
    );

    $nodeB = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000002'),
        new NodeType('review'),
        [],
    );

    $transitionAB = new WorkflowTransition(
        PublicId::fromString('019a0000-0000-7000-8000-000000000003'),
        $nodeA->id(),
        $nodeB->id(),
        TransitionType::Exclusive,
        [],
    );

    $transitionBA = new WorkflowTransition(
        PublicId::fromString('019a0000-0000-7000-8000-000000000004'),
        $nodeB->id(),
        $nodeA->id(),
        TransitionType::Exclusive,
        [],
    );

    $version = WorkflowVersion::reconstitute(
        PublicId::fromString('019a0000-0000-7000-8000-000000000005'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000006'),
        WorkflowVersionStatus::Draft,
        [$nodeA, $nodeB],
        [$transitionAB, $transitionBA],
    );

    expect(fn () => (new GraphValidator)->validate($version))
        ->toThrow(DomainException::class);
});

it('accepts a valid acyclic workflow graph', function () {
    $nodeA = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000001'),
        NodeType::start(),
        [],
    );

    $nodeB = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000002'),
        new NodeType('review'),
        [],
    );

    $nodeC = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000003'),
        NodeType::end(),
        [],
    );

    $transitionAB = new WorkflowTransition(
        PublicId::fromString('019a0000-0000-7000-8000-000000000004'),
        $nodeA->id(),
        $nodeB->id(),
        TransitionType::Exclusive,
        [],
    );

    $transitionBC = new WorkflowTransition(
        PublicId::fromString('019a0000-0000-7000-8000-000000000005'),
        $nodeB->id(),
        $nodeC->id(),
        TransitionType::Exclusive,
        [],
    );

    $version = WorkflowVersion::reconstitute(
        PublicId::fromString('019a0000-0000-7000-8000-000000000006'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000007'),
        WorkflowVersionStatus::Draft,
        [$nodeA, $nodeB, $nodeC],
        [$transitionAB, $transitionBC],
    );

    expect(fn () => (new GraphValidator)->validate($version))
        ->not->toThrow(DomainException::class);
});

it('detects cycles in disconnected graph components', function () {
    $nodeA = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000001'),
        new NodeType('review'),
        [],
    );

    $nodeB = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000002'),
        new NodeType('review'),
        [],
    );

    $nodeC = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000003'),
        new NodeType('review'),
        [],
    );

    $nodeD = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000004'),
        new NodeType('review'),
        [],
    );

    $transitions = [
        new WorkflowTransition(
            PublicId::fromString('019a0000-0000-7000-8000-000000000005'),
            $nodeA->id(),
            $nodeB->id(),
            TransitionType::Exclusive,
            [],
        ),
        new WorkflowTransition(
            PublicId::fromString('019a0000-0000-7000-8000-000000000006'),
            $nodeC->id(),
            $nodeD->id(),
            TransitionType::Exclusive,
            [],
        ),
        new WorkflowTransition(
            PublicId::fromString('019a0000-0000-7000-8000-000000000007'),
            $nodeD->id(),
            $nodeC->id(),
            TransitionType::Exclusive,
            [],
        ),
    ];

    $version = WorkflowVersion::reconstitute(
        PublicId::fromString('019a0000-0000-7000-8000-000000000008'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000009'),
        WorkflowVersionStatus::Draft,
        [$nodeA, $nodeB, $nodeC, $nodeD],
        $transitions,
    );

    expect(fn () => (new GraphValidator)->validate($version))
        ->toThrow(DomainException::class);
});

it('accepts parallel branches that converge without cycles', function () {
    $ids = [
        '019a0000-0000-7000-8000-000000000001',
        '019a0000-0000-7000-8000-000000000002',
        '019a0000-0000-7000-8000-000000000003',
        '019a0000-0000-7000-8000-000000000004',
        '019a0000-0000-7000-8000-000000000005',
    ];

    $nodes = array_map(
        fn (int $index, string $id): WorkflowNode => new WorkflowNode(
            PublicId::fromString($id),
            match ($index) {
                0 => NodeType::start(),
                4 => NodeType::end(),
                default => new NodeType('review'),
            },
            [],
        ),
        array_keys($ids),
        $ids,
    );

    $transitions = [
        [$nodes[0], $nodes[1]],
        [$nodes[0], $nodes[2]],
        [$nodes[1], $nodes[3]],
        [$nodes[2], $nodes[3]],
        [$nodes[3], $nodes[4]],
    ];

    $workflowTransitions = [];

    foreach ($transitions as $index => [$source, $target]) {
        $workflowTransitions[] = new WorkflowTransition(
            PublicId::fromString(sprintf(
                '019a0000-0000-7000-8000-%012d',
                $index + 10,
            )),
            $source->id(),
            $target->id(),
            TransitionType::Exclusive,
            [],
        );
    }

    $version = WorkflowVersion::reconstitute(
        PublicId::fromString('019a0000-0000-7000-8000-000000000006'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000007'),
        WorkflowVersionStatus::Draft,
        $nodes,
        $workflowTransitions,
    );

    expect(fn () => (new GraphValidator)->validate($version))
        ->not->toThrow(DomainException::class);
});

it('rejects a node connected to itself', function () {
    $node = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000001'),
        new NodeType('review'),
        [],
    );

    $transition = new WorkflowTransition(
        PublicId::fromString('019a0000-0000-7000-8000-000000000002'),
        $node->id(),
        $node->id(),
        TransitionType::Exclusive,
        [],
    );

    $version = WorkflowVersion::reconstitute(
        PublicId::fromString('019a0000-0000-7000-8000-000000000003'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000004'),
        WorkflowVersionStatus::Draft,
        [$node],
        [$transition],
    );

    expect(fn () => (new GraphValidator)->validate($version))
        ->toThrow(DomainException::class);
});

it('rejects multiple independent acyclic graph components', function () {
    $nodes = [
        new WorkflowNode(
            PublicId::fromString('019a0000-0000-7000-8000-000000000001'),
            NodeType::start(),
            [],
        ),
        new WorkflowNode(
            PublicId::fromString('019a0000-0000-7000-8000-000000000002'),
            NodeType::end(),
            [],
        ),
        new WorkflowNode(
            PublicId::fromString('019a0000-0000-7000-8000-000000000003'),
            new NodeType('review'),
            [],
        ),
        new WorkflowNode(
            PublicId::fromString('019a0000-0000-7000-8000-000000000004'),
            NodeType::end(),
            [],
        ),
    ];

    $transitions = [
        new WorkflowTransition(
            PublicId::fromString('019a0000-0000-7000-8000-000000000005'),
            $nodes[0]->id(),
            $nodes[1]->id(),
            TransitionType::Exclusive,
            [],
        ),
        new WorkflowTransition(
            PublicId::fromString('019a0000-0000-7000-8000-000000000006'),
            $nodes[2]->id(),
            $nodes[3]->id(),
            TransitionType::Exclusive,
            [],
        ),
    ];

    $version = WorkflowVersion::reconstitute(
        PublicId::fromString('019a0000-0000-7000-8000-000000000007'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000008'),
        WorkflowVersionStatus::Draft,
        $nodes,
        $transitions,
    );

    expect(fn () => (new GraphValidator)->validate($version))
        ->toThrow(DomainException::class);
});

it('accepts multiple transitions between the same nodes', function () {
    $nodeA = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000001'),
        NodeType::start(),
        [],
    );

    $nodeB = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000002'),
        NodeType::end(),
        [],
    );

    $transitionOne = new WorkflowTransition(
        PublicId::fromString('019a0000-0000-7000-8000-000000000003'),
        $nodeA->id(),
        $nodeB->id(),
        TransitionType::Exclusive,
        ['condition' => 'approved'],
    );

    $transitionTwo = new WorkflowTransition(
        PublicId::fromString('019a0000-0000-7000-8000-000000000004'),
        $nodeA->id(),
        $nodeB->id(),
        TransitionType::Exclusive,
        ['condition' => 'verified'],
    );

    $version = WorkflowVersion::reconstitute(
        PublicId::fromString('019a0000-0000-7000-8000-000000000005'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000006'),
        WorkflowVersionStatus::Draft,
        [$nodeA, $nodeB],
        [$transitionOne, $transitionTwo],
    );

    expect(fn () => (new GraphValidator)->validate($version))
        ->not->toThrow(DomainException::class);
});

it('rejects an empty workflow graph', function () {
    $version = new WorkflowVersion(
        PublicId::fromString('019a0000-0000-7000-8000-000000000001'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000002'),
    );

    expect(fn () => (new GraphValidator)->validate($version))
        ->toThrow(DomainException::class);
});

it('respects transition direction when detecting cycles', function () {
    $nodes = [];

    for ($index = 1; $index <= 3; $index++) {
        $nodes[] = new WorkflowNode(
            PublicId::fromString(sprintf(
                '019a0000-0000-7000-8000-%012d',
                $index,
            )),
            match ($index) {
                1 => NodeType::start(),
                3 => NodeType::end(),
                default => new NodeType('review'),
            },
            [],
        );
    }

    $transitions = [
        new WorkflowTransition(
            PublicId::fromString('019a0000-0000-7000-8000-000000000004'),
            $nodes[0]->id(),
            $nodes[1]->id(),
            TransitionType::Exclusive,
            [],
        ),
        new WorkflowTransition(
            PublicId::fromString('019a0000-0000-7000-8000-000000000005'),
            $nodes[1]->id(),
            $nodes[2]->id(),
            TransitionType::Exclusive,
            [],
        ),
    ];

    $version = WorkflowVersion::reconstitute(
        PublicId::fromString('019a0000-0000-7000-8000-000000000006'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000007'),
        WorkflowVersionStatus::Draft,
        $nodes,
        $transitions,
    );

    expect(fn () => (new GraphValidator)->validate($version))
        ->not->toThrow(DomainException::class);
});

it('rejects a cycle spanning multiple nodes', function () {
    $nodes = [];

    for ($index = 1; $index <= 4; $index++) {
        $nodes[] = new WorkflowNode(
            PublicId::fromString(sprintf(
                '019a0000-0000-7000-8000-%012d',
                $index,
            )),
            new NodeType('review'),
            [],
        );
    }

    $transitions = [];

    $edges = [
        [0, 1],
        [1, 2],
        [2, 3],
        [3, 0],
    ];

    foreach ($edges as $index => [$source, $target]) {
        $transitions[] = new WorkflowTransition(
            PublicId::fromString(sprintf(
                '019a0000-0000-7000-8000-%012d',
                $index + 5,
            )),
            $nodes[$source]->id(),
            $nodes[$target]->id(),
            TransitionType::Exclusive,
            [],
        );
    }

    $version = WorkflowVersion::reconstitute(
        PublicId::fromString('019a0000-0000-7000-8000-000000000009'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000010'),
        WorkflowVersionStatus::Draft,
        $nodes,
        $transitions,
    );

    expect(fn () => (new GraphValidator)->validate($version))
        ->toThrow(DomainException::class);
});

it('detects a cycle in one branch of a branching graph', function () {
    $nodes = [];

    for ($index = 1; $index <= 5; $index++) {
        $nodes[] = new WorkflowNode(
            PublicId::fromString(sprintf(
                '019a0000-0000-7000-8000-%012d',
                $index,
            )),
            new NodeType('review'),
            [],
        );
    }

    $edges = [
        [0, 1],
        [0, 3],
        [1, 2],
        [2, 0],
        [3, 4],
    ];

    $transitions = [];

    foreach ($edges as $index => [$source, $target]) {
        $transitions[] = new WorkflowTransition(
            PublicId::fromString(sprintf(
                '019a0000-0000-7000-8000-%012d',
                $index + 6,
            )),
            $nodes[$source]->id(),
            $nodes[$target]->id(),
            TransitionType::Exclusive,
            [],
        );
    }

    $version = WorkflowVersion::reconstitute(
        PublicId::fromString('019a0000-0000-7000-8000-000000000011'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000012'),
        WorkflowVersionStatus::Draft,
        $nodes,
        $transitions,
    );

    expect(fn () => new GraphValidator()->validate($version))
        ->toThrow(DomainException::class);
});

it('accepts a diamond-shaped acyclic workflow graph', function () {
    $nodes = [];

    for ($index = 1; $index <= 4; $index++) {
        $nodes[] = new WorkflowNode(
            PublicId::fromString(sprintf(
                '019a0000-0000-7000-8000-%012d',
                $index,
            )),
            match ($index) {
                1 => NodeType::start(),
                4 => NodeType::end(),
                default => new NodeType('review'),
            },
            [],
        );
    }

    $edges = [
        [0, 1],
        [0, 2],
        [1, 3],
        [2, 3],
    ];

    $transitions = [];

    foreach ($edges as $index => [$source, $target]) {
        $transitions[] = new WorkflowTransition(
            PublicId::fromString(sprintf(
                '019a0000-0000-7000-8000-%012d',
                $index + 5,
            )),
            $nodes[$source]->id(),
            $nodes[$target]->id(),
            TransitionType::Exclusive,
            [],
        );
    }

    $version = WorkflowVersion::reconstitute(
        PublicId::fromString('019a0000-0000-7000-8000-000000000009'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000010'),
        WorkflowVersionStatus::Draft,
        $nodes,
        $transitions,
    );

    expect(fn () => new GraphValidator()->validate($version))
        ->not->toThrow(DomainException::class);
});

it('returns validation evidence for a valid workflow graph', function () {
    $nodeA = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000001'),
        NodeType::start(),
        [],
    );

    $nodeB = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000002'),
        NodeType::end(),
        [],
    );

    $transition = new WorkflowTransition(
        PublicId::fromString('019a0000-0000-7000-8000-000000000003'),
        $nodeA->id(),
        $nodeB->id(),
        TransitionType::Exclusive,
        [],
    );

    $version = WorkflowVersion::reconstitute(
        PublicId::fromString('019a0000-0000-7000-8000-000000000004'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000005'),
        WorkflowVersionStatus::Draft,
        [$nodeA, $nodeB],
        [$transition],
    );

    $result = (new GraphValidator)->validate($version);

    expect($result)
        ->toBeInstanceOf(GraphValidationResult::class)
        ->and($result->workflowVersionId()->equals($version->id()))
        ->toBeTrue()
        ->and($result->graphFingerprint())
        ->toBe((new GraphFingerprint)->generate($version));
});
