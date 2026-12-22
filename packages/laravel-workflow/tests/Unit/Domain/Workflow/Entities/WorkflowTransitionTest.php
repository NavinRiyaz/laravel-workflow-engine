<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;

function createTestWorkflowTransition(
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

beforeEach(function (): void {
    $this->transitionId = PublicId::fromString(
        '01933b5e-7b00-7000-8000-000000000020',
    );

    $this->sourceNodeId = PublicId::fromString(
        '01933b5e-7b00-7000-8000-000000000021',
    );

    $this->targetNodeId = PublicId::fromString(
        '01933b5e-7b00-7000-8000-000000000022',
    );
});

it('creates a workflow transition', function (): void {
    $transition = new WorkflowTransition(
        $this->transitionId,
        $this->sourceNodeId,
        $this->targetNodeId,
        TransitionType::Exclusive,
        [],
    );

    expect($transition->id())->toEqual($this->transitionId)
        ->and($transition->sourceNodeId())->toEqual($this->sourceNodeId)
        ->and($transition->targetNodeId())->toEqual($this->targetNodeId)
        ->and($transition->type())->toBe(TransitionType::Exclusive)
        ->and($transition->configuration())->toBe([]);
});

it('supports every transition type', function (
    TransitionType $type,
): void {
    $transition = createTestWorkflowTransition(
        '01933b5e-7b00-7000-8000-000000000020',
        '01933b5e-7b00-7000-8000-000000000021',
        '01933b5e-7b00-7000-8000-000000000022',
        $type,
    );

    expect($transition->type())->toBe($type);
})->with([
    'exclusive' => [TransitionType::Exclusive],
    'inclusive' => [TransitionType::Inclusive],
    'parallel' => [TransitionType::Parallel],
    'default fallback' => [TransitionType::Fallback],
]);

it('stores transition configuration', function (): void {
    $configuration = [
        'condition' => [
            'field' => 'application.status',
            'operator' => 'equals',
            'value' => 'approved',
        ],
        'priority' => 10,
    ];

    $transition = createTestWorkflowTransition(
        '01933b5e-7b00-7000-8000-000000000020',
        '01933b5e-7b00-7000-8000-000000000021',
        '01933b5e-7b00-7000-8000-000000000022',
        TransitionType::Exclusive,
        $configuration,
    );

    expect($transition->configuration())->toBe($configuration);
});

it('returns an independent configuration array', function (): void {
    $transition = createTestWorkflowTransition(
        '01933b5e-7b00-7000-8000-000000000020',
        '01933b5e-7b00-7000-8000-000000000021',
        '01933b5e-7b00-7000-8000-000000000022',
        TransitionType::Exclusive,
        ['priority' => 10],
    );

    $configuration = $transition->configuration();
    $configuration['priority'] = 99;

    expect($transition->configuration())->toBe([
        'priority' => 10,
    ]);
});

it('rejects numeric top-level configuration keys', function (): void {
    new WorkflowTransition(
        $this->transitionId,
        $this->sourceNodeId,
        $this->targetNodeId,
        TransitionType::Exclusive,
        ['invalid-key'],
    );
})->throws(InvalidArgumentException::class);

it('returns the configured human-task outcome', function (array $configuration, ?string $expected): void {
    $transition = new WorkflowTransition(
        PublicId::fromString('019a0000-0000-7000-8000-000000000201'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000202'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000203'),
        TransitionType::Exclusive,
        $configuration,
    );

    expect($transition->outcome())->toBe($expected);
})->with([
    'configured' => [['outcome' => 'approved'], 'approved'],
    'missing' => [[], null],
    'empty string' => [['outcome' => ''], null],
    'not a string' => [['outcome' => 1], null],
]);

it('returns the configured condition rule', function (array $configuration, ?array $expected): void {
    $transition = new WorkflowTransition(
        PublicId::fromString('019a0000-0000-7000-8000-000000000211'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000212'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000213'),
        TransitionType::Exclusive,
        $configuration,
    );

    expect($transition->condition())->toBe($expected);
})->with([
    'configured' => [
        ['condition' => ['field' => 'category', 'operator' => 'exists']],
        ['field' => 'category', 'operator' => 'exists'],
    ],
    'missing' => [[], null],
    'not a rule' => [['condition' => 'approved'], null],
]);

it('reads its loop configuration', function (array $configuration, bool $isLoop, ?int $maxIterations): void {
    $transition = new WorkflowTransition(
        PublicId::fromString('019a0000-0000-7000-8000-000000000221'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000222'),
        PublicId::fromString('019a0000-0000-7000-8000-000000000223'),
        TransitionType::Exclusive,
        $configuration,
    );

    expect($transition->isLoop())->toBe($isLoop)
        ->and($transition->maxIterations())->toBe($maxIterations);
})->with([
    'loop' => [['max_iterations' => 3], true, 3],
    'loop with an invalid limit' => [['max_iterations' => '3'], true, null],
    'not a loop' => [[], false, null],
]);
