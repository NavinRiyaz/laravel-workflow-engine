<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;

it('creates each core node type from its identifier', function (string $value): void {
    expect((new NodeType($value))->value())->toBe($value);
})->with([
    'start' => 'core.start',
    'human task' => 'core.human_task',
    'action' => 'core.action',
    'end' => 'core.end',
    'parallel split' => 'core.parallel',
    'join' => 'core.join',
    'decision' => 'core.decision',
]);

it('rejects node types that are not core node types', function (string $value): void {
    new NodeType($value);
})->with([
    'empty' => '',
    'unprefixed' => 'start',
    'custom' => 'acme.document-verification',
    'uppercase' => 'CORE.START',
    'surrounding whitespace' => ' core.start ',
    'PHP class name' => 'App\\Workflow\\ReviewNode',
])->throws(InvalidArgumentException::class);

it('creates the core node types through named constructors', function (): void {
    expect(NodeType::start()->value())->toBe('core.start')
        ->and(NodeType::humanTask()->value())->toBe('core.human_task')
        ->and(NodeType::action()->value())->toBe('core.action')
        ->and(NodeType::end()->value())->toBe('core.end')
        ->and(NodeType::parallel()->value())->toBe('core.parallel')
        ->and(NodeType::join()->value())->toBe('core.join')
        ->and(NodeType::decision()->value())->toBe('core.decision');
});

it('classifies each core node type', function (): void {
    expect(NodeType::start()->isStart())->toBeTrue()
        ->and(NodeType::humanTask()->isHumanTask())->toBeTrue()
        ->and(NodeType::action()->isAction())->toBeTrue()
        ->and(NodeType::end()->isEnd())->toBeTrue()
        ->and(NodeType::action()->isHumanTask())->toBeFalse()
        ->and(NodeType::humanTask()->isAction())->toBeFalse()
        ->and(NodeType::start()->isEnd())->toBeFalse()
        ->and(NodeType::parallel()->isParallel())->toBeTrue()
        ->and(NodeType::join()->isJoin())->toBeTrue()
        ->and(NodeType::join()->isParallel())->toBeFalse()
        ->and(NodeType::decision()->isDecision())->toBeTrue()
        ->and(NodeType::start()->isDecision())->toBeFalse();
});

it('compares node types by value', function (): void {
    expect(NodeType::action()->equals(new NodeType('core.action')))->toBeTrue()
        ->and(NodeType::action()->equals(NodeType::humanTask()))->toBeFalse();
});

it('converts the node type to its string representation', function (): void {
    expect((string) NodeType::humanTask())->toBe('core.human_task');
});
