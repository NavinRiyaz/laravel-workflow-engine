<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Services;

use DomainException;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\GraphValidationResult;

final class GraphValidator
{
    public function __construct(
        private readonly GraphFingerprint $fingerprinter = new GraphFingerprint,
    ) {}

    public function validate(WorkflowVersion $version): GraphValidationResult
    {
        /** @var array<string, list<string>> $adjacencyList */
        $adjacencyList = [];

        /** @var array<string, int> $incomingCounts */
        $incomingCounts = [];

        /** @var array<string, bool> $startNodes */
        $startNodes = [];

        /** @var array<string, bool> $endNodes */
        $endNodes = [];

        foreach ($version->nodes() as $node) {
            $nodeId = $node->id()->toString();

            $adjacencyList[$nodeId] = [];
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
        }

        // Preserve cycle detection as an independent graph check.
        /** @var array<string, int> $states */
        $states = [];

        foreach (array_keys($adjacencyList) as $nodeId) {
            if (($states[$nodeId] ?? 0) === 0) {
                $this->visit($nodeId, $adjacencyList, $states);
            }
        }

        $this->validateStructure(
            $adjacencyList,
            $incomingCounts,
            $startNodes,
            $endNodes,
        );

        $this->validateHumanTaskOutcomes($version);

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
     * Each human-task outcome must select exactly one outgoing transition (ADR-068).
     */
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
