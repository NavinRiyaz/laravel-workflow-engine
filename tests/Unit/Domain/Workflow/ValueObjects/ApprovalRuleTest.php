<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\ApprovalStrategy;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\ApprovalRule;

it('reads an approval rule from node configuration', function (): void {
    $rule = ApprovalRule::fromConfiguration(['strategy' => 'threshold', 'outcome' => 'approved', 'count' => 2]);

    expect($rule->strategy())->toBe(ApprovalStrategy::Threshold)
        ->and($rule->outcome())->toBe('approved')
        ->and($rule->isMultiApproval())->toBeTrue();
});

it('counts only the approval outcome of a multi-approval rule as a vote', function (): void {
    $rule = ApprovalRule::fromConfiguration(['strategy' => 'all', 'outcome' => 'approved']);

    expect($rule->countsAsVote('approved'))->toBeTrue()
        ->and($rule->countsAsVote('rejected'))->toBeFalse()
        ->and(ApprovalRule::any()->countsAsVote('approved'))->toBeFalse();
});

it('works out how many approvals are needed', function (array $configuration, int $assignees, int $required): void {
    expect(ApprovalRule::fromConfiguration($configuration)->requiredApprovals($assignees))->toBe($required);
})->with([
    'any' => [['strategy' => 'any'], 3, 1],
    'all' => [['strategy' => 'all', 'outcome' => 'approved'], 3, 3],
    'threshold' => [['strategy' => 'threshold', 'outcome' => 'approved', 'count' => 2], 5, 2],
]);

it('rejects a malformed approval rule', function (mixed $configuration, string $message): void {
    expect(fn () => ApprovalRule::fromConfiguration($configuration))->toThrow(DomainException::class, $message);
})->with([
    'not an object' => ['all', 'Human task approval must be an object.'],
    'unknown strategy' => [['strategy' => 'most'], 'A human task has an unknown approval strategy.'],
    'all without outcome' => [['strategy' => 'all'], 'A multi-approval human task must name its approval outcome.'],
    'threshold without count' => [['strategy' => 'threshold', 'outcome' => 'approved'], 'A threshold approval needs a whole number count from 2 to 100.'],
    'threshold of one' => [['strategy' => 'threshold', 'outcome' => 'approved', 'count' => 1], 'A threshold approval needs a whole number count from 2 to 100.'],
    'threshold as text' => [['strategy' => 'threshold', 'outcome' => 'approved', 'count' => '2'], 'A threshold approval needs a whole number count from 2 to 100.'],
]);
