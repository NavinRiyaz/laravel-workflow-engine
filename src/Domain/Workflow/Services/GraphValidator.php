<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Services;

use DomainException;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\ResubmissionAssignment;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\GraphValidationResult;

final class GraphValidator
{
    private const MAX_LOOP_ITERATIONS = 100;

    private const MAX_TITLE_LENGTH = 100;

    public function __construct(
        private readonly GraphFingerprint $fingerprinter = new GraphFingerprint,
        private readonly ConditionEvaluator $conditions = new ConditionEvaluator,
        private readonly ParallelBlockValidator $parallelBlocks = new ParallelBlockValidator,
    ) {}

    public function validate(WorkflowVersion $version): GraphValidationResult
    {
        /** @var array<string, list<string>> $adjacencyList */
        $adjacencyList = [];

        /**
         * The graph without loop transitions; it must have no cycles (ADR-071).
         *
         * @var array<string, list<string>> $forwardList
         */
        $forwardList = [];

        /** @var array<string, int> $incomingCounts */
        $incomingCounts = [];

        /** @var array<string, bool> $startNodes */
        $startNodes = [];

        /** @var array<string, bool> $endNodes */
        $endNodes = [];

        foreach ($version->nodes() as $node) {
            $nodeId = $node->id()->toString();

            $adjacencyList[$nodeId] = [];
            $forwardList[$nodeId] = [];
            $incomingCounts[$nodeId] = 0;

            if ($node->type()->isStart()) {
                $startNodes[$nodeId] = true;
            }

            if ($node->type()->isEnd()) {
                $endNodes[$nodeId] = true;
            }

            if ($node->type()->isAction() && $node->action() === null) {
                throw new DomainException(
                    'A workflow action node must define an action identifier.'
                );
            }
        }

        foreach ($version->transitions() as $transition) {
            $sourceId = $transition->sourceNodeId()->toString();
            $targetId = $transition->targetNodeId()->toString();

            $adjacencyList[$sourceId][] = $targetId;
            $incomingCounts[$targetId]++;

            if (! $transition->isLoop()) {
                $forwardList[$sourceId][] = $targetId;
            }
        }

        // Every cycle must pass through a configured loop transition.
        /** @var array<string, int> $states */
        $states = [];

        foreach (array_keys($forwardList) as $nodeId) {
            if (($states[$nodeId] ?? 0) === 0) {
                $this->visit($nodeId, $forwardList, $states);
            }
        }

        $this->validateLoops($version, $forwardList);

        $this->validateStructure(
            $adjacencyList,
            $incomingCounts,
            $startNodes,
            $endNodes,
        );

        $this->parallelBlocks->validate($version);
        $this->validateHumanTaskOutcomes($version);
        $this->validateHumanTaskApprovals($version);
        $this->validateHumanTaskDeadlines($version);
        $this->validateHumanTaskAssignments($version);
        $this->validateHumanTaskTitles($version);
        $this->validateSeparationOfDuties($version);
        $this->validateRouting($version);
        $this->validateDecisions($version);

        return new GraphValidationResult(
            $version->id(),
            $this->fingerprinter->generate($version),
        );
    }

    /**
     * @param  array<string, list<string>>  $adjacencyList
     * @param  array<string, int>  $incomingCounts
     * @param  array<string, bool>  $startNodes
     * @param  array<string, bool>  $endNodes
     */
    private function validateStructure(
        array $adjacencyList,
        array $incomingCounts,
        array $startNodes,
        array $endNodes,
    ): void {
        if (count($startNodes) !== 1) {
            throw new DomainException(
                'A workflow graph must contain exactly one start node.'
            );
        }

        if ($endNodes === []) {
            throw new DomainException(
                'A workflow graph must contain at least one end node.'
            );
        }

        $startNodeId = array_key_first($startNodes);

        if ($incomingCounts[$startNodeId] !== 0) {
            throw new DomainException(
                'A workflow start node cannot have incoming transitions.'
            );
        }

        foreach ($endNodes as $endNodeId => $_) {
            if ($adjacencyList[$endNodeId] !== []) {
                throw new DomainException(
                    'A workflow end node cannot have outgoing transitions.'
                );
            }
        }

        foreach ($adjacencyList as $nodeId => $targets) {
            if (
                ! isset($endNodes[$nodeId])
                && $targets === []
            ) {
                throw new DomainException(
                    'Every non-terminal workflow node must have an outgoing transition.'
                );
            }
        }

        $this->validateReachability($startNodeId, $adjacencyList);
    }

    /**
     * A loop transition needs a limit, a way to stop looping and an earlier target (ADR-071).
     *
     * @param  array<string, list<string>>  $forwardList
     */
    private function validateLoops(WorkflowVersion $version, array $forwardList): void
    {
        foreach ($version->transitions() as $transition) {
            if (! $transition->isLoop()) {
                continue;
            }

            $maxIterations = $transition->maxIterations();

            if ($maxIterations === null || $maxIterations < 1 || $maxIterations > self::MAX_LOOP_ITERATIONS) {
                throw new DomainException(sprintf(
                    'A workflow loop transition must allow between 1 and %d iterations.',
                    self::MAX_LOOP_ITERATIONS,
                ));
            }

            // The loop is only taken when an outcome or condition chooses it.
            $source = $version->node($transition->sourceNodeId());
            $isSelectable = $source !== null && $source->type()->isHumanTask()
                ? $transition->outcome() !== null
                : $transition->condition() !== null;

            if (! $isSelectable) {
                throw new DomainException(
                    'A workflow loop transition must be selected by a human task outcome or a condition.'
                );
            }

            $canReachSource = $this->canReach(
                $transition->targetNodeId()->toString(),
                $transition->sourceNodeId()->toString(),
                $forwardList,
            );

            if (! $canReachSource) {
                throw new DomainException(
                    'A workflow loop transition must point back to an earlier node.'
                );
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $adjacencyList
     */
    private function canReach(string $fromId, string $toId, array $adjacencyList): bool
    {
        $visited = [$fromId => true];
        $queue = [$fromId];

        while ($queue !== []) {
            $nodeId = array_shift($queue);

            if ($nodeId === $toId) {
                return true;
            }

            foreach ($adjacencyList[$nodeId] ?? [] as $targetId) {
                if (! isset($visited[$targetId])) {
                    $visited[$targetId] = true;
                    $queue[] = $targetId;
                }
            }
        }

        return false;
    }

    /**
     * Outgoing transitions must route deterministically (ADR-067, ADR-069).
     */
    private function validateRouting(WorkflowVersion $version): void
    {
        foreach ($version->nodes() as $node) {
            $outgoing = array_filter(
                $version->transitions(),
                fn (WorkflowTransition $transition): bool => $transition->sourceNodeId()->equals($node->id()),
            );

            foreach ($outgoing as $transition) {
                if (
                    array_key_exists('condition', $transition->configuration())
                    && $transition->condition() === null
                ) {
                    throw new DomainException('A workflow condition must be a rule object.');
                }
            }

            if ($node->type()->isHumanTask()) {
                foreach ($outgoing as $transition) {
                    if ($transition->condition() !== null) {
                        throw new DomainException(
                            'Human task transitions route by outcome and cannot have conditions.'
                        );
                    }
                }

                continue;
            }

            // Parallel and inclusive transitions are designed separately (ADR-061).
            $routed = array_filter(
                $outgoing,
                fn (WorkflowTransition $transition): bool => in_array(
                    $transition->type(),
                    [TransitionType::Exclusive, TransitionType::Fallback],
                    true,
                ),
            );

            $conditionalCount = 0;
            $fallbackCount = 0;

            foreach ($routed as $transition) {
                $condition = $transition->condition();

                if ($condition === null) {
                    if ($transition->type() === TransitionType::Fallback) {
                        $fallbackCount++;
                    }

                    continue;
                }

                if ($transition->type() !== TransitionType::Exclusive) {
                    throw new DomainException('Only exclusive workflow transitions can have conditions.');
                }

                $this->conditions->assertValid($condition);
                $conditionalCount++;
            }

            if ($conditionalCount === 0) {
                if (count($routed) > 1) {
                    throw new DomainException(
                        'A workflow node with several outgoing transitions must route them with conditions.'
                    );
                }

                continue;
            }

            if ($fallbackCount > 1 || $conditionalCount + $fallbackCount !== count($routed)) {
                throw new DomainException(
                    'Conditional routing allows only conditional exclusive transitions and at most one fallback transition.'
                );
            }
        }
    }

    /**
     * Each human-task outcome must select exactly one outgoing transition (ADR-068).
     */
    /**
     * Every human task must say who it is assigned to (ADR-074).
     */
    private function validateHumanTaskAssignments(WorkflowVersion $version): void
    {
        foreach ($version->nodes() as $node) {
            if (! $node->type()->isHumanTask()) {
                continue;
            }

            if ($node->assignees() === []) {
                throw new DomainException(
                    'A workflow human task must define at least one assignee.'
                );
            }

            if ($node->resubmissionAssignment() === ResubmissionAssignment::SpecificAssignee) {
                $node->specificAssignee();
            }
        }
    }

    private function validateHumanTaskApprovals(WorkflowVersion $version): void
    {
        foreach ($version->nodes() as $node) {
            if (! $node->type()->isHumanTask()) {
                continue;
            }

            $approval = $node->approval();

            if (! $approval->isMultiApproval()) {
                continue;
            }

            if (! in_array($approval->outcome(), $node->outcomes(), true)) {
                throw new DomainException(
                    'A human task approval outcome must be one of its outcomes.'
                );
            }

            if ($node->resubmissionAssignment() !== ResubmissionAssignment::NodeAssignment) {
                throw new DomainException(
                    'A multi-approval human task must be resubmitted to its node assignment, so every assignee votes again.'
                );
            }
        }
    }

    /**
     * Excluded deciders must come from other human tasks of this version (ADR-083).
     */
    private function validateSeparationOfDuties(WorkflowVersion $version): void
    {
        foreach ($version->nodes() as $node) {
            if (! $node->type()->isHumanTask()) {
                continue;
            }

            foreach ($node->separationOfDuties()->excludeDecidersOf() as $nodeId) {
                $other = $version->node($nodeId);

                if ($other === null || ! $other->type()->isHumanTask() || $nodeId->equals($node->id())) {
                    throw new DomainException(
                        'A human task can only exclude the deciders of other human tasks in the same workflow.'
                    );
                }
            }
        }
    }

    private function validateHumanTaskDeadlines(WorkflowVersion $version): void
    {
        foreach ($version->nodes() as $node) {
            if ($node->type()->isHumanTask()) {
                $node->deadline();
            } elseif (array_key_exists('deadline', $node->configuration())) {
                throw new DomainException('Only human tasks can have a deadline.');
            }
        }
    }

    /**
     * A decision chooses between paths, so it needs at least one condition
     * and exactly one fallback for when none matches (ADR-089). The general
     * routing rules have already checked the conditions themselves.
     */
    private function validateDecisions(WorkflowVersion $version): void
    {
        foreach ($version->nodes() as $node) {
            if (! $node->type()->isDecision()) {
                continue;
            }

            $outgoing = array_filter(
                $version->transitions(),
                fn (WorkflowTransition $transition): bool => $transition->sourceNodeId()->equals($node->id()),
            );
            $fallbacks = array_filter(
                $outgoing,
                fn (WorkflowTransition $transition): bool => $transition->type() === TransitionType::Fallback,
            );
            $conditional = array_filter(
                $outgoing,
                fn (WorkflowTransition $transition): bool => $transition->condition() !== null,
            );

            if (count($fallbacks) !== 1 || $conditional === []) {
                throw new DomainException(
                    'A decision needs at least one conditional transition and exactly one fallback transition.'
                );
            }
        }
    }

    private function validateHumanTaskTitles(WorkflowVersion $version): void
    {
        foreach ($version->nodes() as $node) {
            if (! $node->type()->isHumanTask() || ! array_key_exists('title', $node->configuration())) {
                continue;
            }

            $title = $node->title();

            if ($title === null || mb_strlen($title) > self::MAX_TITLE_LENGTH) {
                throw new DomainException(
                    sprintf('A workflow human task title must be a non-blank text of at most %d characters.', self::MAX_TITLE_LENGTH)
                );
            }
        }
    }

    private function validateHumanTaskOutcomes(WorkflowVersion $version): void
    {
        foreach ($version->nodes() as $node) {
            if (! $node->type()->isHumanTask()) {
                continue;
            }

            $outcomes = $node->outcomes();

            if ($outcomes === [] || count(array_unique($outcomes)) !== count($outcomes)) {
                throw new DomainException(
                    'A workflow human task must define a list of unique outcomes.'
                );
            }

            foreach ($outcomes as $outcome) {
                if (preg_match('/^[a-z][a-z0-9_]*$/D', $outcome) !== 1) {
                    throw new DomainException(
                        'A workflow human task outcome must be a lowercase identifier.'
                    );
                }
            }

            $transitionOutcomes = [];

            foreach ($version->transitions() as $transition) {
                if ($transition->sourceNodeId()->equals($node->id())) {
                    $transitionOutcomes[] = $transition->outcome();
                }
            }

            sort($outcomes);
            sort($transitionOutcomes);

            if ($transitionOutcomes !== $outcomes) {
                throw new DomainException(
                    'Each human task outcome must have exactly one outgoing transition.'
                );
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $adjacencyList
     */
    private function validateReachability(
        string $startNodeId,
        array $adjacencyList,
    ): void {
        /** @var array<string, bool> $visited */
        $visited = [$startNodeId => true];

        /** @var list<string> $queue */
        $queue = [$startNodeId];

        $index = 0;

        while (isset($queue[$index])) {
            $nodeId = $queue[$index];

            foreach ($adjacencyList[$nodeId] as $targetId) {
                if (! isset($visited[$targetId])) {
                    $visited[$targetId] = true;
                    $queue[] = $targetId;
                }
            }

            $index++;
        }

        if (count($visited) !== count($adjacencyList)) {
            throw new DomainException(
                'Every workflow node must be reachable from the start node.'
            );
        }
    }

    /**
     * @param  array<string, list<string>>  $adjacencyList
     * @param  array<string, int>  $states
     */
    private function visit(
        string $nodeId,
        array $adjacencyList,
        array &$states,
    ): void {
        $states[$nodeId] = 1;

        foreach ($adjacencyList[$nodeId] as $targetId) {
            $targetState = $states[$targetId] ?? 0;

            if ($targetState === 1) {
                throw new DomainException(
                    'Workflow graphs cannot contain arbitrary cycles.'
                );
            }

            if ($targetState === 0) {
                $this->visit($targetId, $adjacencyList, $states);
            }
        }

        $states[$nodeId] = 2;
    }
}
