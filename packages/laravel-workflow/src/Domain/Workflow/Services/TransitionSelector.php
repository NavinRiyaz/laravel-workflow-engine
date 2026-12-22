<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Services;

use DomainException;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;

/**
 * Selects the outgoing transition to follow (ADR-067, ADR-069).
 */
final readonly class TransitionSelector
{
    public function __construct(
        private ConditionEvaluator $conditions = new ConditionEvaluator,
    ) {}

    /**
     * @param  list<WorkflowTransition>  $outgoing
     * @param  array<array-key, mixed>  $contextData
     */
    public function select(array $outgoing, array $contextData): WorkflowTransition
    {
        if ($outgoing === []) {
            throw new DomainException('The workflow node has no outgoing transition to follow.');
        }

        // A single transition without a condition is always followed.
        if (count($outgoing) === 1 && $outgoing[0]->condition() === null) {
            return $outgoing[0];
        }

        $matches = [];
        $fallback = null;

        foreach ($outgoing as $transition) {
            $condition = $transition->condition();

            if ($transition->type() === TransitionType::Fallback && $condition === null) {
                $fallback = $transition;
            } elseif ($condition !== null && $this->conditions->matches($condition, $contextData)) {
                $matches[] = $transition;
            }
        }

        if (count($matches) > 1) {
            throw new DomainException('More than one conditional workflow transition matches.');
        }

        if ($matches !== []) {
            return $matches[0];
        }

        return $fallback ?? throw new DomainException(
            'No conditional workflow transition matches and no fallback transition exists.'
        );
    }
}
