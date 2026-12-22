<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowVersionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Services\GraphValidator;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;

function createStructuralTestNode(
    int $id,
    NodeType $type,
): WorkflowNode {
    return new WorkflowNode(
        PublicId::fromString(sprintf(
            '019a0000-0000-7000-8000-%012d',
            $id,
        )),
        $type,
        $type->isAction() ? ['action' => 'tests.review'] : [],
    );
}

function createStructuralTestTransition(
    int $id,
    WorkflowNode $source,
    WorkflowNode $target,
): WorkflowTransition {
    return new WorkflowTransition(
        PublicId::fromString(sprintf(
            '019a0000-0000-7000-8000-%012d',
            $id,
        )),
        $source->id(),
        $target->id(),
        TransitionType::Exclusive,
        [],
    );
}

function createStructuralTestVersion(
    array $nodes,
    array $transitions,
): WorkflowVersion {
    return WorkflowVersion::reconstitute(
        PublicId::fromString(
            '019a0000-0000-7000-8000-000000000100',
        ),
        PublicId::fromString(
            '019a0000-0000-7000-8000-000000000101',
        ),
        WorkflowVersionStatus::Draft,
        $nodes,
        $transitions,
    );
}

it('accepts a structurally valid workflow graph', function (): void {
    $start = createStructuralTestNode(1, NodeType::start());
    $review = createStructuralTestNode(2, NodeType::action());
    $end = createStructuralTestNode(3, NodeType::end());

    $version = createStructuralTestVersion(
        [$start, $review, $end],
        [
            createStructuralTestTransition(10, $start, $review),
            createStructuralTestTransition(11, $review, $end),
        ],
    );

    expect(fn () => (new GraphValidator)->validate($version))
        ->not->toThrow(DomainException::class);
});

it('rejects an empty workflow graph', function (): void {
    $version = createStructuralTestVersion([], []);

    expect(fn () => (new GraphValidator)->validate($version))
        ->toThrow(DomainException::class);
});

it('rejects a workflow without a start node', function (): void {
    $review = createStructuralTestNode(1, NodeType::action());
    $end = createStructuralTestNode(2, NodeType::end());

    $version = createStructuralTestVersion(
        [$review, $end],
        [createStructuralTestTransition(10, $review, $end)],
    );

    expect(fn () => (new GraphValidator)->validate($version))
        ->toThrow(DomainException::class);
});

it('rejects a workflow with multiple start nodes', function (): void {
    $startOne = createStructuralTestNode(1, NodeType::start());
    $startTwo = createStructuralTestNode(2, NodeType::start());
    $end = createStructuralTestNode(3, NodeType::end());

    $version = createStructuralTestVersion(
        [$startOne, $startTwo, $end],
        [
            createStructuralTestTransition(10, $startOne, $end),
            createStructuralTestTransition(11, $startTwo, $end),
        ],
    );

    expect(fn () => (new GraphValidator)->validate($version))
        ->toThrow(DomainException::class);
});

it('rejects a workflow without an end node', function (): void {
    $start = createStructuralTestNode(1, NodeType::start());
    $review = createStructuralTestNode(2, NodeType::action());

    $version = createStructuralTestVersion(
        [$start, $review],
        [createStructuralTestTransition(10, $start, $review)],
    );

    expect(fn () => (new GraphValidator)->validate($version))
        ->toThrow(DomainException::class);
});

it('rejects a start node with incoming transitions', function (): void {
    $start = createStructuralTestNode(1, NodeType::start());
    $review = createStructuralTestNode(2, NodeType::action());
    $end = createStructuralTestNode(3, NodeType::end());
    $external = createStructuralTestNode(4, NodeType::action());

    $version = createStructuralTestVersion(
        [$start, $review, $end, $external],
        [
            createStructuralTestTransition(10, $start, $review),
            createStructuralTestTransition(11, $review, $end),
            createStructuralTestTransition(12, $external, $start),
        ],
    );

    expect(fn () => (new GraphValidator)->validate($version))
        ->toThrow(DomainException::class);
});

it('rejects an end node with outgoing transitions', function (): void {
    $start = createStructuralTestNode(1, NodeType::start());
    $review = createStructuralTestNode(2, NodeType::action());
    $end = createStructuralTestNode(3, NodeType::end());
    $external = createStructuralTestNode(4, NodeType::action());

    $version = createStructuralTestVersion(
        [$start, $review, $end, $external],
        [
            createStructuralTestTransition(10, $start, $review),
            createStructuralTestTransition(11, $review, $end),
            createStructuralTestTransition(12, $end, $external),
        ],
    );

    expect(fn () => (new GraphValidator)->validate($version))
        ->toThrow(DomainException::class);
});

it('rejects unreachable nodes', function (): void {
    $start = createStructuralTestNode(1, NodeType::start());
    $review = createStructuralTestNode(2, NodeType::action());
    $end = createStructuralTestNode(3, NodeType::end());
    $unreachable = createStructuralTestNode(4, NodeType::action());

    $version = createStructuralTestVersion(
        [$start, $review, $end, $unreachable],
        [
            createStructuralTestTransition(10, $start, $review),
            createStructuralTestTransition(11, $review, $end),
        ],
    );

    expect(fn () => (new GraphValidator)->validate($version))
        ->toThrow(DomainException::class);
});

it('rejects non-terminal nodes without outgoing transitions', function (): void {
    $start = createStructuralTestNode(1, NodeType::start());
    $review = createStructuralTestNode(2, NodeType::action());
    $anotherReview = createStructuralTestNode(3, NodeType::action());
    $end = createStructuralTestNode(4, NodeType::end());

    $version = createStructuralTestVersion(
        [$start, $review, $anotherReview, $end],
        [
            createStructuralTestTransition(10, $start, $review),
            createStructuralTestTransition(11, $review, $end),
        ],
    );

    expect(fn () => (new GraphValidator)->validate($version))
        ->toThrow(DomainException::class);
});
