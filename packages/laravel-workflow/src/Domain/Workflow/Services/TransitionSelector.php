<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Services;

use DomainException;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\TransitionSelection;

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
    public function select(array $outgoing, array $contextData): TransitionSelection
    {
        if ($outgoing === []) {
            throw new DomainException('The workflow node has no outgoing transition to follow.');
        }

        // A single transition without a condition is always followed.
        if (count($outgoing) === 1 && $outgoing[0]->condition() === null) {
            return new TransitionSelection($outgoing[0]);
        }

        $matches = [];
        $fallback = null;
        $evaluated = [];

        foreach ($outgoing as $transition) {
            $condition = $transition->condition();

            if ($condition === null) {
                if ($transition->type() === TransitionType::Fallback) {
                    $fallback = $transition;
                }

                continue;
            }

            $matched = $this->conditions->matches($condition, $contextData);
            $evaluated[$transition->id()->toString()] = $matched;

            if ($matched) {
                $matches[] = $transition;
            }
        }

        if (count($matches) > 1) {
            throw new DomainException('More than one conditional workflow transition matches.');
        }

        $selected = $matches[0] ?? $fallback ?? throw new DomainException(
            'No conditional workflow transition matches and no fallback transition exists.'
        );

        return new TransitionSelection($selected, $evaluated);
    }
}
