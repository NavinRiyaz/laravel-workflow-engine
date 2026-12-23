<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects;

use DomainException;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\ApprovalStrategy;

/**
 * How a human task's approval outcome is decided (ADR-022, ADR-081).
 *
 * With ALL or THRESHOLD, the approval outcome needs several votes; any
 * other outcome is decided by the first assignee who chooses it.
 */
final readonly class ApprovalRule
{
    private const MAX_COUNT = 100;

    public function __construct(
        private ApprovalStrategy $strategy,
        private ?string $outcome = null,
        private ?int $count = null,
    ) {
        if ($strategy === ApprovalStrategy::Any) {
            return;
        }

        if ($outcome === null || trim($outcome) === '') {
            throw new DomainException('A multi-approval human task must name its approval outcome.');
        }

        if ($strategy === ApprovalStrategy::Threshold && ($count === null || $count < 2 || $count > self::MAX_COUNT)) {
            throw new DomainException(sprintf(
                'A threshold approval needs a whole number count from 2 to %d.',
                self::MAX_COUNT,
            ));
        }
    }

    public static function any(): self
    {
        return new self(ApprovalStrategy::Any);
    }

    /**
     * @throws DomainException When the configuration is malformed.
     */
    public static function fromConfiguration(mixed $configuration): self
    {
        if (! is_array($configuration)) {
            throw new DomainException('Human task approval must be an object.');
        }

        $strategy = $configuration['strategy'] ?? null;
        $outcome = $configuration['outcome'] ?? null;
        $count = $configuration['count'] ?? null;

        return new self(
            strategy: (is_string($strategy) ? ApprovalStrategy::tryFrom($strategy) : null)
                ?? throw new DomainException('A human task has an unknown approval strategy.'),
            outcome: is_string($outcome) ? $outcome : null,
            count: is_int($count) ? $count : null,
        );
    }

    public function strategy(): ApprovalStrategy
    {
        return $this->strategy;
    }

    public function outcome(): ?string
    {
        return $this->outcome;
    }

    public function isMultiApproval(): bool
    {
        return $this->strategy !== ApprovalStrategy::Any;
    }

    /**
     * Whether choosing this outcome is a vote rather than a decision.
     */
    public function countsAsVote(string $outcome): bool
    {
        return $this->isMultiApproval() && $outcome === $this->outcome;
    }

    /**
     * Approvals needed when the task was assigned to this many people.
     */
    public function requiredApprovals(int $assignees): int
    {
        return match ($this->strategy) {
            ApprovalStrategy::Any => 1,
            ApprovalStrategy::All => $assignees,
            ApprovalStrategy::Threshold => (int) $this->count,
        };
    }
}
