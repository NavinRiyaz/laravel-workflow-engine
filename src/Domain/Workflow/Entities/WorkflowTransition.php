<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities;

use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\WorkflowConfiguration;

final readonly class WorkflowTransition
{
    private WorkflowConfiguration $configuration;

    /**
     * @param  array<array-key, mixed>  $configuration
     */
    public function __construct(
        private PublicId $id,
        private PublicId $sourceNodeId,
        private PublicId $targetNodeId,
        private TransitionType $type,
        array $configuration,
    ) {
        $this->configuration = new WorkflowConfiguration($configuration);
    }

    public function id(): PublicId
    {
        return $this->id;
    }

    public function sourceNodeId(): PublicId
    {
        return $this->sourceNodeId;
    }

    public function targetNodeId(): PublicId
    {
        return $this->targetNodeId;
    }

    public function type(): TransitionType
    {
        return $this->type;
    }

    /**
     * @return array<string, mixed>
     */
    public function configuration(): array
    {
        return $this->configuration->toArray();
    }

    /**
     * The human-task outcome that selects this transition (ADR-068).
     */
    public function outcome(): ?string
    {
        $outcome = $this->configuration()['outcome'] ?? null;

        return is_string($outcome) && $outcome !== '' ? $outcome : null;
    }

    /**
     * The condition rule that selects this transition (ADR-069), if any.
     *
     * @return array<array-key, mixed>|null
     */
    public function condition(): ?array
    {
        $condition = $this->configuration()['condition'] ?? null;

        return is_array($condition) ? $condition : null;
    }

    /**
     * Whether this transition is a configured loop back to an earlier node (ADR-071).
     */
    public function isLoop(): bool
    {
        return array_key_exists('max_iterations', $this->configuration());
    }

    /**
     * How many times this loop transition may be followed in one workflow
     * instance, or null when not configured as a whole number.
     */
    public function maxIterations(): ?int
    {
        $maxIterations = $this->configuration()['max_iterations'] ?? null;

        return is_int($maxIterations) ? $maxIterations : null;
    }
}
