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
        NodeType::action(),
        ['action' => 'tests.review'],
    );

    $nodeB = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000002'),
        NodeType::action(),
        ['action' => 'tests.review'],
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
        NodeType::action(),
        ['action' => 'tests.review'],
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
        NodeType::action(),
        ['action' => 'tests.review'],
    );

    $nodeB = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000002'),
        NodeType::action(),
        ['action' => 'tests.review'],
    );

    $nodeC = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000003'),
        NodeType::action(),
        ['action' => 'tests.review'],
    );

    $nodeD = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000004'),
        NodeType::action(),
        ['action' => 'tests.review'],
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

it('accepts parallel branches that meet at their join', function (): void {
    expect((new GraphValidator)->validate(createParallelVersion()))
        ->toBeInstanceOf(GraphValidationResult::class);
});

it('rejects a node connected to itself', function () {
    $node = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000001'),
        NodeType::action(),
        ['action' => 'tests.review'],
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
            NodeType::action(),
            ['action' => 'tests.review'],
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
        ['condition' => ['field' => 'status', 'operator' => 'equals', 'value' => 'approved']],
    );

    $transitionTwo = new WorkflowTransition(
        PublicId::fromString('019a0000-0000-7000-8000-000000000004'),
        $nodeA->id(),
        $nodeB->id(),
        TransitionType::Exclusive,
        ['condition' => ['field' => 'status', 'operator' => 'equals', 'value' => 'verified']],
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
                default => NodeType::action(),
            },
            ['action' => 'tests.review'],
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
            NodeType::action(),
            ['action' => 'tests.review'],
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
            NodeType::action(),
            ['action' => 'tests.review'],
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
                default => NodeType::action(),
            },
            ['action' => 'tests.review'],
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
            $index === 1 ? TransitionType::Fallback : TransitionType::Exclusive,
            $index === 0
                ? ['condition' => ['field' => 'route', 'operator' => 'equals', 'value' => 'left']]
                : [],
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

/**
 * Start -> human task -> one end node per transition outcome.
 *
 * @param  array<array-key, mixed>  $taskConfiguration
 * @param  list<string|null>  $transitionOutcomes
 */
function createHumanTaskOutcomeVersion(array $taskConfiguration, array $transitionOutcomes): WorkflowVersion
{
    $version = new WorkflowVersion(
        PublicId::fromString('019a0000-0000-7000-8000-000000000100'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000101'),
    );

    $start = new WorkflowNode(PublicId::fromString('019a0000-0000-7000-8000-000000000110'), NodeType::start(), []);
    $task = new WorkflowNode(PublicId::fromString('019a0000-0000-7000-8000-000000000111'), NodeType::humanTask(), $taskConfiguration + ['assignees' => [['type' => 'role', 'id' => 'reviewers']]]);

    $version->addNode($start);
    $version->addNode($task);

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString('019a0000-0000-7000-8000-000000000120'),
        $start->id(),
        $task->id(),
        TransitionType::Exclusive,
        [],
    ));

    foreach ($transitionOutcomes as $index => $outcome) {
        $end = new WorkflowNode(
            PublicId::fromString(sprintf('019a0000-0000-7000-8000-%012d', 130 + $index)),
            NodeType::end(),
            [],
        );

        $version->addNode($end);

        $version->addTransition(new WorkflowTransition(
            PublicId::fromString(sprintf('019a0000-0000-7000-8000-%012d', 140 + $index)),
            $task->id(),
            $end->id(),
            TransitionType::Exclusive,
            $outcome === null ? [] : ['outcome' => $outcome],
        ));
    }

    return $version;
}

it('accepts a human task whose outcomes each have one transition', function (): void {
    $version = createHumanTaskOutcomeVersion(
        ['outcomes' => ['approved', 'rejected']],
        ['rejected', 'approved'],
    );

    expect((new GraphValidator)->validate($version))
        ->toBeInstanceOf(GraphValidationResult::class);
});

it('rejects a human task with invalid outcomes', function (array $configuration, string $message): void {
    $version = createHumanTaskOutcomeVersion($configuration, ['approved']);

    expect(fn () => (new GraphValidator)->validate($version))
        ->toThrow(DomainException::class, $message);
})->with([
    'missing' => [[], 'A workflow human task must define a list of unique outcomes.'],
    'empty' => [['outcomes' => []], 'A workflow human task must define a list of unique outcomes.'],
    'duplicate' => [['outcomes' => ['approved', 'approved']], 'A workflow human task must define a list of unique outcomes.'],
    'not a string' => [['outcomes' => ['approved', 1]], 'A workflow human task must define a list of unique outcomes.'],
    'not an identifier' => [['outcomes' => ['Approved']], 'A workflow human task outcome must be a lowercase identifier.'],
]);

it('rejects human task transitions that do not match its outcomes', function (array $transitionOutcomes): void {
    $version = createHumanTaskOutcomeVersion(
        ['outcomes' => ['approved', 'rejected']],
        $transitionOutcomes,
    );

    expect(fn () => (new GraphValidator)->validate($version))
        ->toThrow(DomainException::class, 'Each human task outcome must have exactly one outgoing transition.');
})->with([
    'outcome without a transition' => [['approved']],
    'transition without an outcome' => [['approved', null]],
    'unknown outcome' => [['approved', 'escalated']],
    'two transitions for one outcome' => [['approved', 'approved', 'rejected']],
]);

/**
 * Start -> action node -> one end node per routed transition.
 *
 * @param  list<array{0: TransitionType, 1: array<string, mixed>}>  $routes
 */
function createRoutingVersion(array $routes, ?NodeType $routingNodeType = null): WorkflowVersion
{
    $version = new WorkflowVersion(
        PublicId::fromString('019a0000-0000-7000-8000-000000000300'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000301'),
    );

    $routingNodeType ??= NodeType::action();

    $start = new WorkflowNode(PublicId::fromString('019a0000-0000-7000-8000-000000000310'), NodeType::start(), []);
    $router = new WorkflowNode(
        PublicId::fromString('019a0000-0000-7000-8000-000000000311'),
        $routingNodeType,
        $routingNodeType->isAction() ? ['action' => 'tests.route'] : ['outcomes' => ['approved']] + ['assignees' => [['type' => 'role', 'id' => 'reviewers']]],
    );

    $version->addNode($start);
    $version->addNode($router);

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString('019a0000-0000-7000-8000-000000000320'),
        $start->id(),
        $router->id(),
        TransitionType::Exclusive,
        [],
    ));

    foreach ($routes as $index => [$type, $configuration]) {
        $end = new WorkflowNode(
            PublicId::fromString(sprintf('019a0000-0000-7000-8000-%012d', 330 + $index)),
            NodeType::end(),
            [],
        );

        $version->addNode($end);

        $version->addTransition(new WorkflowTransition(
            PublicId::fromString(sprintf('019a0000-0000-7000-8000-%012d', 340 + $index)),
            $router->id(),
            $end->id(),
            $type,
            $configuration,
        ));
    }

    return $version;
}

function routingCondition(string $category): array
{
    return ['condition' => ['field' => 'category', 'operator' => 'equals', 'value' => $category]];
}

it('accepts conditional transitions with one fallback', function (): void {
    $version = createRoutingVersion([
        [TransitionType::Exclusive, routingCondition('industrial')],
        [TransitionType::Exclusive, routingCondition('commercial')],
        [TransitionType::Fallback, []],
    ]);

    expect((new GraphValidator)->validate($version))->toBeInstanceOf(GraphValidationResult::class);
});

it('rejects routing that is not deterministic', function (array $routes, string $message): void {
    expect(fn () => (new GraphValidator)->validate(createRoutingVersion($routes)))
        ->toThrow(DomainException::class, $message);
})->with([
    'two transitions without conditions' => [
        [[TransitionType::Exclusive, []], [TransitionType::Exclusive, []]],
        'A workflow node with several outgoing transitions must route them with conditions.',
    ],
    'two fallbacks' => [
        [[TransitionType::Exclusive, routingCondition('industrial')], [TransitionType::Fallback, []], [TransitionType::Fallback, []]],
        'Conditional routing allows only conditional exclusive transitions and at most one fallback transition.',
    ],
    'conditional mixed with unconditional' => [
        [[TransitionType::Exclusive, routingCondition('industrial')], [TransitionType::Exclusive, []]],
        'Conditional routing allows only conditional exclusive transitions and at most one fallback transition.',
    ],
    'condition on a fallback' => [
        [[TransitionType::Exclusive, routingCondition('industrial')], [TransitionType::Fallback, routingCondition('commercial')]],
        'Only exclusive workflow transitions can have conditions.',
    ],
    'condition that is not a rule' => [
        [[TransitionType::Exclusive, ['condition' => 'approved']]],
        'A workflow condition must be a rule object.',
    ],
    'invalid rule' => [
        [[TransitionType::Exclusive, ['condition' => ['field' => 'category', 'operator' => 'like', 'value' => 'a']]]],
        'A workflow condition uses an unsupported operator.',
    ],
]);

it('rejects conditions on human task transitions', function (): void {
    $version = createRoutingVersion(
        [[TransitionType::Exclusive, ['outcome' => 'approved'] + routingCondition('industrial')]],
        NodeType::humanTask(),
    );

    expect(fn () => (new GraphValidator)->validate($version))
        ->toThrow(DomainException::class, 'Human task transitions route by outcome and cannot have conditions.');
});

/**
 * Start -> clerk -> director -> end, with a configurable transition from
 * the director back to the clerk.
 *
 * @param  array<string, mixed>  $loopConfiguration
 */
function createLoopVersion(array $loopConfiguration, bool $directorIsAction = false): WorkflowVersion
{
    $version = new WorkflowVersion(
        PublicId::fromString('019a0000-0000-7000-8000-000000000400'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000401'),
    );

    $start = new WorkflowNode(PublicId::fromString('019a0000-0000-7000-8000-000000000410'), NodeType::start(), []);
    $clerk = new WorkflowNode(PublicId::fromString('019a0000-0000-7000-8000-000000000411'), NodeType::humanTask(), ['outcomes' => ['approved']] + ['assignees' => [['type' => 'role', 'id' => 'reviewers']]]);
    $director = $directorIsAction
        ? new WorkflowNode(PublicId::fromString('019a0000-0000-7000-8000-000000000412'), NodeType::action(), ['action' => 'tests.check'])
        : new WorkflowNode(PublicId::fromString('019a0000-0000-7000-8000-000000000412'), NodeType::humanTask(), ['outcomes' => ['approved', 'send_back']] + ['assignees' => [['type' => 'role', 'id' => 'reviewers']]]);
    $end = new WorkflowNode(PublicId::fromString('019a0000-0000-7000-8000-000000000413'), NodeType::end(), []);

    foreach ([$start, $clerk, $director, $end] as $node) {
        $version->addNode($node);
    }

    $transitions = [
        [$start, $clerk, TransitionType::Exclusive, []],
        [$clerk, $director, TransitionType::Exclusive, ['outcome' => 'approved']],
        [$director, $end, $directorIsAction ? TransitionType::Fallback : TransitionType::Exclusive, $directorIsAction ? [] : ['outcome' => 'approved']],
        [$director, $clerk, TransitionType::Exclusive, $loopConfiguration],
    ];

    foreach ($transitions as $index => [$source, $target, $type, $configuration]) {
        $version->addTransition(new WorkflowTransition(
            PublicId::fromString(sprintf('019a0000-0000-7000-8000-%012d', 420 + $index)),
            $source->id(),
            $target->id(),
            $type,
            $configuration,
        ));
    }

    return $version;
}

it('accepts a configured loop back to an earlier node', function (array $loopConfiguration, bool $directorIsAction): void {
    expect((new GraphValidator)->validate(createLoopVersion($loopConfiguration, $directorIsAction)))
        ->toBeInstanceOf(GraphValidationResult::class);
})->with([
    'human task outcome' => [['outcome' => 'send_back', 'max_iterations' => 3], false],
    'condition' => [['condition' => ['field' => 'verified', 'operator' => 'equals', 'value' => false], 'max_iterations' => 1], true],
]);

it('rejects a cycle that is not configured as a loop', function (): void {
    expect(fn () => (new GraphValidator)->validate(createLoopVersion(['outcome' => 'send_back'])))
        ->toThrow(DomainException::class, 'Workflow graphs cannot contain arbitrary cycles.');
});

it('rejects invalid loop limits', function (mixed $maxIterations): void {
    expect(fn () => (new GraphValidator)->validate(createLoopVersion(['outcome' => 'send_back', 'max_iterations' => $maxIterations])))
        ->toThrow(DomainException::class, 'A workflow loop transition must allow between 1 and 100 iterations.');
})->with([
    'zero' => [0],
    'above the maximum' => [101],
    'not a whole number' => ['3'],
]);

it('rejects a loop that nothing selects', function (): void {
    $loopVersion = createLoopVersion(['max_iterations' => 2], directorIsAction: true);

    expect(fn () => (new GraphValidator)->validate($loopVersion))
        ->toThrow(DomainException::class, 'A workflow loop transition must be selected by a human task outcome or a condition.');
});

it('rejects a loop that does not point back to an earlier node', function (): void {
    $version = createRoutingVersion([
        [TransitionType::Exclusive, routingCondition('industrial') + ['max_iterations' => 2]],
        [TransitionType::Fallback, []],
    ]);

    expect(fn () => (new GraphValidator)->validate($version))
        ->toThrow(DomainException::class, 'A workflow loop transition must point back to an earlier node.');
});

it('accepts valid human task assignment configuration', function (array $assignment): void {
    $version = createHumanTaskOutcomeVersion(['outcomes' => ['approved']] + $assignment, ['approved']);

    expect((new GraphValidator)->validate($version))
        ->toBeInstanceOf(GraphValidationResult::class);
})->with([
    'default policy' => [[]],
    'node assignment' => [['resubmission_assignment' => 'node_assignment']],
    'specific assignee' => [['resubmission_assignment' => 'specific_assignee', 'specific_assignee' => ['type' => 'user', 'id' => 'director:1']]],
]);

it('accepts a multi-approval human task', function (array $approval): void {
    $version = createHumanTaskOutcomeVersion(['outcomes' => ['approved'], 'approval' => $approval], ['approved']);

    expect((new GraphValidator)->validate($version))->toBeInstanceOf(GraphValidationResult::class);
})->with([
    'all' => [['strategy' => 'all', 'outcome' => 'approved']],
    'threshold' => [['strategy' => 'threshold', 'outcome' => 'approved', 'count' => 3]],
]);

it('rejects an invalid multi-approval human task', function (array $configuration, string $message): void {
    $version = createHumanTaskOutcomeVersion(['outcomes' => ['approved']] + $configuration, ['approved']);

    expect(fn () => (new GraphValidator)->validate($version))->toThrow(DomainException::class, $message);
})->with([
    'unknown approval outcome' => [['approval' => ['strategy' => 'all', 'outcome' => 'accepted']], 'A human task approval outcome must be one of its outcomes.'],
    'resubmits to one person' => [
        ['approval' => ['strategy' => 'all', 'outcome' => 'approved'], 'resubmission_assignment' => 'previous_assignee'],
        'A multi-approval human task must be resubmitted to its node assignment, so every assignee votes again.',
    ],
    'malformed approval' => [['approval' => ['strategy' => 'all']], 'A multi-approval human task must name its approval outcome.'],
]);

it('accepts a human task title', function (): void {
    $version = createHumanTaskOutcomeVersion(['outcomes' => ['approved'], 'title' => 'Clerk review'], ['approved']);

    expect((new GraphValidator)->validate($version))
        ->toBeInstanceOf(GraphValidationResult::class);
});

it('rejects an invalid human task title', function (mixed $title): void {
    $version = createHumanTaskOutcomeVersion(['outcomes' => ['approved'], 'title' => $title], ['approved']);

    expect(fn () => (new GraphValidator)->validate($version))
        ->toThrow(DomainException::class, 'A workflow human task title must be a non-blank text of at most 100 characters.');
})->with([
    'blank' => [' '],
    'not a string' => [[1]],
    'too long' => [str_repeat('a', 101)],
]);

it('rejects invalid human task assignment configuration', function (array $configuration, string $message): void {
    $version = new WorkflowVersion(
        PublicId::fromString('019a0000-0000-7000-8000-000000000800'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000801'),
    );

    $start = new WorkflowNode(PublicId::fromString('019a0000-0000-7000-8000-000000000810'), NodeType::start(), []);
    $task = new WorkflowNode(PublicId::fromString('019a0000-0000-7000-8000-000000000811'), NodeType::humanTask(), ['outcomes' => ['approved']] + $configuration);
    $end = new WorkflowNode(PublicId::fromString('019a0000-0000-7000-8000-000000000812'), NodeType::end(), []);

    foreach ([$start, $task, $end] as $node) {
        $version->addNode($node);
    }

    $version->addTransition(new WorkflowTransition(PublicId::fromString('019a0000-0000-7000-8000-000000000820'), $start->id(), $task->id(), TransitionType::Exclusive, []));
    $version->addTransition(new WorkflowTransition(PublicId::fromString('019a0000-0000-7000-8000-000000000821'), $task->id(), $end->id(), TransitionType::Exclusive, ['outcome' => 'approved']));

    expect(fn () => (new GraphValidator)->validate($version))
        ->toThrow(DomainException::class, $message);
})->with([
    'missing assignees' => [[], 'A workflow human task must define at least one assignee.'],
    'empty assignees' => [['assignees' => []], 'A workflow human task must define at least one assignee.'],
    'malformed assignee' => [['assignees' => [['id' => 'clerk']]], 'An assignment target must contain a type and an id.'],
    'unknown policy' => [['assignees' => [['type' => 'role', 'id' => 'clerk']], 'resubmission_assignment' => 'anyone'], 'A human task has an unknown resubmission assignment policy.'],
    'specific policy without target' => [['assignees' => [['type' => 'role', 'id' => 'clerk']], 'resubmission_assignment' => 'specific_assignee'], 'An assignment target must contain a type and an id.'],
]);

/**
 * Start -> clerk task -> director task (with the given rules) -> end, plus an unused action.
 *
 * @param  array<array-key, mixed>  $rules
 */
function createSeparationVersion(mixed $rules): WorkflowVersion
{
    $version = new WorkflowVersion(
        PublicId::fromString('019a0000-0000-7000-8000-000000000900'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000901'),
    );
    $assignees = [['type' => 'role', 'id' => 'reviewers']];
    $nodes = [
        new WorkflowNode(PublicId::fromString('019a0000-0000-7000-8000-000000000910'), NodeType::start(), []),
        new WorkflowNode(PublicId::fromString('019a0000-0000-7000-8000-000000000911'), NodeType::humanTask(), ['outcomes' => ['approved'], 'assignees' => $assignees]),
        new WorkflowNode(PublicId::fromString('019a0000-0000-7000-8000-000000000912'), NodeType::humanTask(), ['outcomes' => ['approved'], 'assignees' => $assignees, 'separation_of_duties' => $rules]),
        new WorkflowNode(PublicId::fromString('019a0000-0000-7000-8000-000000000913'), NodeType::end(), []),
    ];

    foreach ($nodes as $node) {
        $version->addNode($node);
    }

    [$start, $clerk, $director, $end] = $nodes;
    $version->addTransition(new WorkflowTransition(PublicId::fromString('019a0000-0000-7000-8000-000000000920'), $start->id(), $clerk->id(), TransitionType::Exclusive, []));
    $version->addTransition(new WorkflowTransition(PublicId::fromString('019a0000-0000-7000-8000-000000000921'), $clerk->id(), $director->id(), TransitionType::Exclusive, ['outcome' => 'approved']));
    $version->addTransition(new WorkflowTransition(PublicId::fromString('019a0000-0000-7000-8000-000000000922'), $director->id(), $end->id(), TransitionType::Exclusive, ['outcome' => 'approved']));

    return $version;
}

it('accepts separation of duties that names an earlier human task', function (): void {
    $version = createSeparationVersion(['exclude_starter' => true, 'exclude_deciders_of' => ['019a0000-0000-7000-8000-000000000911']]);

    expect((new GraphValidator)->validate($version))->toBeInstanceOf(GraphValidationResult::class);
});

it('rejects invalid separation of duties', function (mixed $rules, string $message): void {
    expect(fn () => (new GraphValidator)->validate(createSeparationVersion($rules)))
        ->toThrow(DomainException::class, $message);
})->with([
    'not an object' => ['yes', 'Human task separation of duties must be an object.'],
    'unknown rule' => [['exclude_everyone' => true], 'Human task separation of duties allows exclude_starter (true or false) and exclude_deciders_of (a list of task IDs).'],
    'starter not a boolean' => [['exclude_starter' => 'yes'], 'Human task separation of duties allows exclude_starter (true or false) and exclude_deciders_of (a list of task IDs).'],
    'deciders not a list' => [['exclude_deciders_of' => '019a0000-0000-7000-8000-000000000911'], 'Human task separation of duties allows exclude_starter (true or false) and exclude_deciders_of (a list of task IDs).'],
    'not an ID' => [['exclude_deciders_of' => ['clerk review']], 'Human task separation of duties must name tasks by their IDs.'],
    'unknown task' => [['exclude_deciders_of' => ['019a0000-0000-7000-8000-000000000999']], 'A human task can only exclude the deciders of other human tasks in the same workflow.'],
    'itself' => [['exclude_deciders_of' => ['019a0000-0000-7000-8000-000000000912']], 'A human task can only exclude the deciders of other human tasks in the same workflow.'],
    'not a human task' => [['exclude_deciders_of' => ['019a0000-0000-7000-8000-000000000910']], 'A human task can only exclude the deciders of other human tasks in the same workflow.'],
]);

/**
 * Start -> split -> (task A, task B) -> join -> end, adjusted by $change.
 *
 * Node IDs: start 0a10, split 0a11, task A 0a12, task B 0a13, join 0a14, end 0a15.
 *
 * @param  array<string, mixed>  $joinConfiguration
 * @param  ?Closure(WorkflowVersion): void  $change
 */
function createParallelVersion(array $joinConfiguration = [], ?Closure $change = null): WorkflowVersion
{
    $id = fn (string $suffix): PublicId => PublicId::fromString('019a0000-0000-7000-8000-'.str_pad($suffix, 12, '0', STR_PAD_LEFT));
    $version = new WorkflowVersion($id('0a00'), $id('0a01'));
    $task = ['outcomes' => ['done'], 'assignees' => [['type' => 'role', 'id' => 'reviewers']]];

    $version->addNode(new WorkflowNode($id('0a10'), NodeType::start(), []));
    $version->addNode(new WorkflowNode($id('0a11'), NodeType::parallel(), []));
    $version->addNode(new WorkflowNode($id('0a12'), NodeType::humanTask(), $task));
    $version->addNode(new WorkflowNode($id('0a13'), NodeType::humanTask(), $task));
    $version->addNode(new WorkflowNode($id('0a14'), NodeType::join(), $joinConfiguration));
    $version->addNode(new WorkflowNode($id('0a15'), NodeType::end(), []));

    $connect = function (string $from, string $to, TransitionType $type = TransitionType::Exclusive, array $configuration = []) use ($version, $id): void {
        $version->addTransition(new WorkflowTransition($id('0b'.substr($from, 2).substr($to, 2)), $id($from), $id($to), $type, $configuration));
    };

    $connect('0a10', '0a11');
    $connect('0a11', '0a12', TransitionType::Parallel);
    $connect('0a11', '0a13', TransitionType::Parallel);
    $connect('0a12', '0a14', configuration: ['outcome' => 'done']);
    $connect('0a13', '0a14', configuration: ['outcome' => 'done']);
    $connect('0a14', '0a15');

    if ($change !== null) {
        $change($version, $connect, $id);
    }

    return $version;
}

it('rejects parallel blocks that are not structured', function (Closure $change, string $message): void {
    expect(fn () => (new GraphValidator)->validate(createParallelVersion(change: $change)))
        ->toThrow(DomainException::class, $message);
})->with([
    'a split with one branch' => [
        function (WorkflowVersion $version, Closure $connect, Closure $id): void {
            $version->removeTransition($id('0b1113'));
            $version->removeTransition($id('0b1314'));
            $version->removeNode($id('0a13'));
        },
        'A parallel split needs at least two branches.',
    ],
    'a non-parallel connection from a split' => [
        fn (WorkflowVersion $version, Closure $connect, Closure $id) => $version->replaceTransition(new WorkflowTransition($id('0b1113'), $id('0a11'), $id('0a13'), TransitionType::Exclusive, [])),
        'Only the connections of a parallel split are parallel, and all of them must be.',
    ],
    'a parallel connection elsewhere' => [
        fn (WorkflowVersion $version, Closure $connect, Closure $id) => $version->replaceTransition(new WorkflowTransition($id('0b1415'), $id('0a14'), $id('0a15'), TransitionType::Parallel, [])),
        'Only the connections of a parallel split are parallel, and all of them must be.',
    ],
    'a condition on a split connection' => [
        fn (WorkflowVersion $version, Closure $connect, Closure $id) => $version->replaceTransition(new WorkflowTransition($id('0b1113'), $id('0a11'), $id('0a13'), TransitionType::Parallel, ['condition' => ['field' => 'a', 'operator' => 'exists']])),
        'The connections of a parallel split cannot have conditions, outcomes or loops.',
    ],
    'a branch that ends the workflow' => [
        function (WorkflowVersion $version, Closure $connect, Closure $id): void {
            $version->addNode(new WorkflowNode($id('0a16'), NodeType::end(), []));
            $version->replaceNode(new WorkflowNode($id('0a13'), NodeType::humanTask(), ['outcomes' => ['done', 'stop'], 'assignees' => [['type' => 'role', 'id' => 'reviewers']]]));
            $connect('0a13', '0a16', configuration: ['outcome' => 'stop']);
        },
        'Every branch of a parallel split must lead to its join.',
    ],
    'branches that share a step' => [
        fn (WorkflowVersion $version, Closure $connect, Closure $id) => $version->replaceTransition(new WorkflowTransition($id('0b1214'), $id('0a12'), $id('0a13'), TransitionType::Exclusive, ['outcome' => 'done'])),
        'Parallel branches cannot share steps.',
    ],
    'a join without a split' => [
        function (WorkflowVersion $version, Closure $connect, Closure $id): void {
            $version->addNode(new WorkflowNode($id('0a16'), NodeType::join(), []));
            $version->removeTransition($id('0b1415'));
            $connect('0a14', '0a16');
            $connect('0a16', '0a15');
        },
        'A join must close exactly one parallel split.',
    ],
    'a threshold above the branches' => [
        fn (WorkflowVersion $version, Closure $connect, Closure $id) => $version->replaceNode(new WorkflowNode($id('0a14'), NodeType::join(), ['policy' => 'threshold', 'count' => 3])),
        'A threshold join cannot need more branches than its parallel split has.',
    ],
    'an unknown join policy' => [
        fn (WorkflowVersion $version, Closure $connect, Closure $id) => $version->replaceNode(new WorkflowNode($id('0a14'), NodeType::join(), ['policy' => 'most'])),
        'A join policy must be all, any or threshold.',
    ],
]);

it('accepts any and threshold joins', function (array $configuration): void {
    expect((new GraphValidator)->validate(createParallelVersion($configuration)))
        ->toBeInstanceOf(GraphValidationResult::class);
})->with([
    'any' => [['policy' => 'any']],
    'threshold' => [['policy' => 'threshold', 'count' => 2]],
]);
