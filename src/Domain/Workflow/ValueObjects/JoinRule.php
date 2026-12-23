<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects;

use DomainException;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\JoinPolicy;

/**
 * How many branches a join waits for (ADR-029, ADR-084).
 */
final readonly class JoinRule
{
    public function __construct(
        private JoinPolicy $policy = JoinPolicy::All,
        private ?int $count = null,
    ) {
        if ($policy === JoinPolicy::Threshold && ($count === null || $count < 2)) {
            throw new DomainException('A threshold join needs a whole number count of at least 2.');
        }
    }

    /**
     * @param  array<string, mixed>  $configuration  The join node's configuration.
     *
     * @throws DomainException When the rule is malformed.
     */
    public static function fromConfiguration(array $configuration): self
    {
        $policy = $configuration['policy'] ?? 'all';
        $policy = is_string($policy) ? JoinPolicy::tryFrom($policy) : null;

        if ($policy === null) {
            throw new DomainException('A join policy must be all, any or threshold.');
        }

        if ($policy !== JoinPolicy::Threshold) {
            return new self($policy);
        }

        $count = $configuration['count'] ?? null;

        return new self($policy, is_int($count) ? $count : null);
    }

    public function policy(): JoinPolicy
    {
        return $this->policy;
    }

    public function count(): ?int
    {
        return $this->count;
    }

    /**
     * The arrivals that complete the join for a split with this many branches.
     */
    public function requiredArrivals(int $branches): int
    {
        return match ($this->policy) {
            JoinPolicy::All => $branches,
            JoinPolicy::Any => 1,
            JoinPolicy::Threshold => (int) $this->count,
        };
    }
}
