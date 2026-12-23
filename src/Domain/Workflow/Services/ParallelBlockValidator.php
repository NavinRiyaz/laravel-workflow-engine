<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Services;

use DomainException;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;

/**
 * Parallel splits must form structured blocks (ADR-084): every branch of a
 * split leads to the same join, branches share no steps, nothing enters a
 * block from outside, and loops stay inside one branch.
 */
final class ParallelBlockValidator
{
    /** @var array<string, WorkflowNode> */
    private array $nodes = [];

    /** @var array<string, list<WorkflowTransition>> */
    private array $outgoing = [];

    /** @var array<string, list<WorkflowTransition>> */
    private array $incoming = [];

    /** @var array<string, array{join: string, nodes: array<string, true>}> */
    private array $blocks = [];

    /** @var array<string, string> Join ID => split ID */
    private array $joins = [];

    public function validate(WorkflowVersion $version): void
    {
        $this->nodes = [];
        $this->outgoing = [];
        $this->incoming = [];
        $this->blocks = [];
        $this->joins = [];

        foreach ($version->nodes() as $node) {
            $this->nodes[$node->id()->toString()] = $node;
        }

        foreach ($version->transitions() as $transition) {
            $this->outgoing[$transition->sourceNodeId()->toString()][] = $transition;
            $this->incoming[$transition->targetNodeId()->toString()][] = $transition;
        }

        foreach ($version->transitions() as $transition) {
            $isFromSplit = $this->nodes[$transition->sourceNodeId()->toString()]->type()->isParallel();

            if (($transition->type() === TransitionType::Parallel) !== $isFromSplit) {
                throw new DomainException('Only the connections of a parallel split are parallel, and all of them must be.');
            }

            if ($isFromSplit && ($transition->condition() !== null || $transition->outcome() !== null || $transition->isLoop())) {
                throw new DomainException('The connections of a parallel split cannot have conditions, outcomes or loops.');
            }
        }

        foreach ($this->nodes as $nodeId => $node) {
            if ($node->type()->isParallel()) {
                $this->block($nodeId);
            }
        }

        foreach ($this->nodes as $nodeId => $node) {
            if ($node->type()->isJoin() && ! isset($this->joins[$nodeId])) {
                throw new DomainException('A join must close exactly one parallel split.');
            }
        }
    }

    /**
     * @return array{join: string, nodes: array<string, true>}
     */
    private function block(string $splitId): array
    {
        if (isset($this->blocks[$splitId])) {
            return $this->blocks[$splitId];
        }

        $branches = $this->outgoing[$splitId] ?? [];

        if (count($branches) < 2) {
            throw new DomainException('A parallel split needs at least two branches.');
        }

        $joinId = null;
        /** @var array<string, int> $branchOf */
        $branchOf = [];

        foreach ($branches as $index => $branch) {
            $queue = [$branch->targetNodeId()->toString()];

            while ($queue !== []) {
                $nodeId = array_shift($queue);

                if (isset($branchOf[$nodeId]) && $branchOf[$nodeId] === $index) {
                    continue;
                }

                $node = $this->nodes[$nodeId];

                if ($node->type()->isJoin()) {
                    if ($joinId !== null && $joinId !== $nodeId) {
                        throw new DomainException('All branches of a parallel split must meet at the same join.');
                    }

                    $joinId = $nodeId;

                    continue;
                }

                if ($node->type()->isEnd() || $node->type()->isStart() || $nodeId === $splitId) {
                    throw new DomainException('Every branch of a parallel split must lead to its join.');
                }

                if (isset($branchOf[$nodeId])) {
                    throw new DomainException('Parallel branches cannot share steps.');
                }

                $branchOf[$nodeId] = $index;
                $next = $this->forwardTargets($nodeId);

                // A nested block belongs to this branch; continue after its join.
                if ($node->type()->isParallel()) {
                    $inner = $this->block($nodeId);

                    foreach (array_keys($inner['nodes']) as $innerId) {
                        $branchOf[$innerId] = $index;
                    }

                    $branchOf[$inner['join']] = $index;
                    $next = $this->forwardTargets($inner['join']);
                }

                array_push($queue, ...$next);
            }
        }

        if ($joinId === null) {
            throw new DomainException('Every branch of a parallel split must lead to its join.');
        }

        if (isset($this->joins[$joinId])) {
            throw new DomainException('A join must close exactly one parallel split.');
        }

        $this->joins[$joinId] = $splitId;
        $this->assertClosed($splitId, $joinId, $branchOf);

        $rule = $this->nodes[$joinId]->joinRule();

        if ($rule->requiredArrivals(count($branches)) > count($branches)) {
            throw new DomainException('A threshold join cannot need more branches than its parallel split has.');
        }

        return $this->blocks[$splitId] = [
            'join' => $joinId,
            'nodes' => array_fill_keys(array_map('strval', array_keys($branchOf)), true),
        ];
    }

    /**
     * Nothing outside a block enters it, and loops stay inside one branch.
     *
     * @param  array<string, int>  $branchOf
     */
    private function assertClosed(string $splitId, string $joinId, array $branchOf): void
    {
        foreach ($branchOf as $nodeId => $branch) {
            foreach ($this->incoming[$nodeId] ?? [] as $transition) {
                $sourceId = $transition->sourceNodeId()->toString();
                $fromSameBranch = ($branchOf[$sourceId] ?? null) === $branch;

                if ($transition->isLoop() ? ! $fromSameBranch : ! $fromSameBranch && $sourceId !== $splitId) {
                    throw new DomainException('Steps inside a parallel branch can only be reached from that branch, and loops cannot leave it.');
                }
            }

            foreach ($this->outgoing[$nodeId] ?? [] as $transition) {
                if ($transition->isLoop() && ($branchOf[$transition->targetNodeId()->toString()] ?? null) !== $branch) {
                    throw new DomainException('Steps inside a parallel branch can only be reached from that branch, and loops cannot leave it.');
                }
            }
        }

        foreach ($this->incoming[$joinId] ?? [] as $transition) {
            if (! isset($branchOf[$transition->sourceNodeId()->toString()])) {
                throw new DomainException('A join can only be reached from the branches of its parallel split.');
            }
        }
    }

    /**
     * @return list<string>
     */
    private function forwardTargets(string $nodeId): array
    {
        $targets = [];

        foreach ($this->outgoing[$nodeId] ?? [] as $transition) {
            if (! $transition->isLoop()) {
                $targets[] = $transition->targetNodeId()->toString();
            }
        }

        return $targets;
    }
}
