<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects;

use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;

/**
 * The selected transition and the result of every condition evaluated to choose it (ADR-067).
 */
final readonly class TransitionSelection
{
    /**
     * @param  array<string, bool>  $evaluatedConditions  Transition public ID => whether its condition matched.
     */
    public function __construct(
        private WorkflowTransition $transition,
        private array $evaluatedConditions = [],
    ) {}

    public function transition(): WorkflowTransition
    {
        return $this->transition;
    }

    /**
     * @return array<string, bool>
     */
    public function evaluatedConditions(): array
    {
        return $this->evaluatedConditions;
    }
}
