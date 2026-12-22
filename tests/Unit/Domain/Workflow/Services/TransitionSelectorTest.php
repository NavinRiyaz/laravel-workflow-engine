<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Services\TransitionSelector;

function selectorTransition(int $id, TransitionType $type, ?string $category = null): WorkflowTransition
{
    return new WorkflowTransition(
        PublicId::fromString(sprintf('019a0000-0000-7000-8000-%012d', $id)),
        PublicId::fromString('019a0000-0000-7000-8000-000000000900'),
        PublicId::fromString(sprintf('019a0000-0000-7000-8000-%012d', $id + 100)),
        $type,
        $category === null
            ? []
            : ['condition' => ['field' => 'category', 'operator' => 'equals', 'value' => $category]],
    );
}

it('follows a single transition without a condition', function (): void {
    $transition = selectorTransition(1, TransitionType::Exclusive);

    expect((new TransitionSelector)->select([$transition], [])->transition())->toBe($transition);
});

it('follows the one matching conditional transition', function (): void {
    $industrial = selectorTransition(1, TransitionType::Exclusive, 'industrial');
    $commercial = selectorTransition(2, TransitionType::Exclusive, 'commercial');
    $fallback = selectorTransition(3, TransitionType::Fallback);

    expect((new TransitionSelector)->select([$industrial, $commercial, $fallback], ['category' => 'commercial'])->transition())
        ->toBe($commercial);
});

it('follows the fallback when no condition matches', function (): void {
    $industrial = selectorTransition(1, TransitionType::Exclusive, 'industrial');
    $fallback = selectorTransition(2, TransitionType::Fallback);

    expect((new TransitionSelector)->select([$industrial, $fallback], ['category' => 'mining'])->transition())
        ->toBe($fallback);
});

it('fails when no condition matches and there is no fallback', function (): void {
    $industrial = selectorTransition(1, TransitionType::Exclusive, 'industrial');

    expect(fn () => (new TransitionSelector)->select([$industrial], ['category' => 'mining']))
        ->toThrow(DomainException::class, 'No conditional workflow transition matches and no fallback transition exists.');
});

it('fails when more than one condition matches', function (): void {
    $first = selectorTransition(1, TransitionType::Exclusive, 'industrial');
    $second = selectorTransition(2, TransitionType::Exclusive, 'industrial');

    expect(fn () => (new TransitionSelector)->select([$first, $second], ['category' => 'industrial']))
        ->toThrow(DomainException::class, 'More than one conditional workflow transition matches.');
});

it('fails when there is no outgoing transition', function (): void {
    expect(fn () => (new TransitionSelector)->select([], []))
        ->toThrow(DomainException::class, 'The workflow node has no outgoing transition to follow.');
});

it('reports the result of every evaluated condition', function (): void {
    $industrial = selectorTransition(1, TransitionType::Exclusive, 'industrial');
    $commercial = selectorTransition(2, TransitionType::Exclusive, 'commercial');
    $fallback = selectorTransition(3, TransitionType::Fallback);

    $selection = (new TransitionSelector)->select([$industrial, $commercial, $fallback], ['category' => 'commercial']);

    expect($selection->evaluatedConditions())->toBe([
        $industrial->id()->toString() => false,
        $commercial->id()->toString() => true,
    ]);
});
