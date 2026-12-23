<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\JoinPolicy;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\JoinRule;

it('counts the arrivals each policy needs', function (array $configuration, int $required): void {
    expect(JoinRule::fromConfiguration($configuration)->requiredArrivals(3))->toBe($required);
})->with([
    'all by default' => [[], 3],
    'all' => [['policy' => 'all'], 3],
    'any' => [['policy' => 'any'], 1],
    'threshold' => [['policy' => 'threshold', 'count' => 2], 2],
]);

it('ignores a count on policies other than threshold', function (): void {
    $rule = JoinRule::fromConfiguration(['policy' => 'any', 'count' => 5]);

    expect($rule->policy())->toBe(JoinPolicy::Any)
        ->and($rule->count())->toBeNull();
});

it('rejects malformed join rules', function (array $configuration, string $message): void {
    expect(fn () => JoinRule::fromConfiguration($configuration))->toThrow(DomainException::class, $message);
})->with([
    'unknown policy' => [['policy' => 'most'], 'A join policy must be all, any or threshold.'],
    'policy not text' => [['policy' => 1], 'A join policy must be all, any or threshold.'],
    'threshold without count' => [['policy' => 'threshold'], 'A threshold join needs a whole number count of at least 2.'],
    'threshold of one' => [['policy' => 'threshold', 'count' => 1], 'A threshold join needs a whole number count of at least 2.'],
    'count not a number' => [['policy' => 'threshold', 'count' => '2'], 'A threshold join needs a whole number count of at least 2.'],
]);
