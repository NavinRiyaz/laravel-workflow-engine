<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates;

use DomainException;
use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowVersionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Services\GraphFingerprint;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\GraphValidationResult;

final class WorkflowVersion
{
    private WorkflowVersionStatus $status;

    private int $revision = 0;

    /** Assigned when the version is first stored (ADR-077). */
    private ?int $number = null;

    /**
     * @var array<string, WorkflowNode>
     */
    private array $nodes = [];

    /**
     * @var array<string, WorkflowTransition>
     */
    private array $transitions = [];

    public function __construct(
        private readonly PublicId $id,
        private readonly PublicId $workflowDefinitionId,
    ) {
        $this->status = WorkflowVersionStatus::Draft;
    }

    public function revision(): int
    {
        return $this->revision;
    }

    /**
     * @param  array<array-key, mixed>  $nodes
     * @param  array<array-key, mixed>  $transitions
     */
    public static function reconstitute(
        PublicId $id,
        PublicId $workflowDefinitionId,
        WorkflowVersionStatus $status,
        array $nodes = [],
        array $transitions = [],
        int $revision = 0,
        ?int $number = null,
    ): self {
        if ($revision < 0) {
            throw new InvalidArgumentException(
                'A workflow version revision cannot be negative.'
            );
        }

        $version = new self($id, $workflowDefinitionId);
        $version->status = $status;
        $version->revision = $revision;
        $version->number = $number;
        $version->setGraph($nodes, $transitions);

        return $version;
    }

    public function number(): ?int
    {
        return $this->number;
    }

    /**
     * Replace the whole graph of a draft, as the designer saves it.
     *
     * @param  array<array-key, mixed>  $nodes
     * @param  array<array-key, mixed>  $transitions
     */
    public function replaceGraph(array $nodes, array $transitions): void
    {
        $this->ensureDraft();

        $this->setGraph($nodes, $transitions);
    }

    public function id(): PublicId
    {
        return $this->id;
    }

    public function workflowDefinitionId(): PublicId
    {
        return $this->workflowDefinitionId;
    }

    public function status(): WorkflowVersionStatus
    {
        return $this->status;
    }

    public function addNode(WorkflowNode $node): void
    {
        $this->ensureDraft();

        $key = $node->id()->toString();

        if (isset($this->nodes[$key])) {
            throw new DomainException(
                'A node with this identifier already exists in the workflow version.'
            );
        }

        $this->nodes[$key] = $node;
    }

    public function addTransition(WorkflowTransition $transition): void
    {
        $this->ensureDraft();

        $key = $transition->id()->toString();

        if (isset($this->transitions[$key])) {
            throw new DomainException(
                'A transition with this identifier already exists in the workflow version.'
            );
        }

        $sourceNodeId = $transition->sourceNodeId()->toString();
        $targetNodeId = $transition->targetNodeId()->toString();

        if (! isset($this->nodes[$sourceNodeId])) {
            throw new DomainException(
                'The transition source node does not exist in this workflow version.'
            );
        }

        if (! isset($this->nodes[$targetNodeId])) {
            throw new DomainException(
                'The transition target node does not exist in this workflow version.'
            );
        }

        $this->transitions[$key] = $transition;
    }

    public function replaceTransition(WorkflowTransition $transition): void
    {
        $this->ensureDraft();

        $key = $transition->id()->toString();

        if (! isset($this->transitions[$key])) {
            throw new DomainException(
                'The transition does not exist in this workflow version.'
            );
        }

        $sourceNodeId = $transition->sourceNodeId()->toString();
        $targetNodeId = $transition->targetNodeId()->toString();

        if (! isset($this->nodes[$sourceNodeId])) {
            throw new DomainException(
                'The transition source node does not exist in this workflow version.'
            );
        }

        if (! isset($this->nodes[$targetNodeId])) {
            throw new DomainException(
                'The transition target node does not exist in this workflow version.'
            );
        }

        $this->transitions[$key] = $transition;
    }

    public function removeTransition(PublicId $transitionId): void
    {
        $this->ensureDraft();

        $key = $transitionId->toString();

        if (! isset($this->transitions[$key])) {
            throw new DomainException(
                'The transition does not exist in this workflow version.'
            );
        }

        unset($this->transitions[$key]);
    }

    public function transition(PublicId $transitionId): ?WorkflowTransition
    {
        return $this->transitions[$transitionId->toString()] ?? null;
    }

    /**
     * @return array<WorkflowTransition>
     */
    public function transitions(): array
    {
        return array_values($this->transitions);
    }

    public function replaceNode(WorkflowNode $node): void
    {
        $this->ensureDraft();

        $key = $node->id()->toString();

        if (! isset($this->nodes[$key])) {
            throw new DomainException(
                'The node does not exist in this workflow version.'
            );
        }

        $this->nodes[$key] = $node;
    }

    public function removeNode(PublicId $nodeId): void
    {
        $this->ensureDraft();

        $key = $nodeId->toString();

        if (! isset($this->nodes[$key])) {
            throw new DomainException(
                'The node does not exist in this workflow version.'
            );
        }

        foreach ($this->transitions as $transition) {
            if (
                $transition->sourceNodeId()->equals($nodeId)
                || $transition->targetNodeId()->equals($nodeId)
            ) {
                throw new DomainException(
                    'A node referenced by a transition cannot be removed.'
                );
            }
        }

        unset($this->nodes[$key]);
    }

    public function node(PublicId $nodeId): ?WorkflowNode
    {
        return $this->nodes[$nodeId->toString()] ?? null;
    }

    /**
     * @return array<WorkflowNode>
     */
    public function nodes(): array
    {
        return array_values($this->nodes);
    }

    public function publish(GraphValidationResult $validationResult): void
    {
        if ($this->status !== WorkflowVersionStatus::Draft) {
            throw new DomainException(
                'Only a draft workflow version can be published.'
            );
        }

        $currentFingerprint = (new GraphFingerprint)->generate($this);

        if (! $validationResult->matches($this->id, $currentFingerprint)) {
            throw new DomainException(
                'The workflow version must be validated against its current graph before publication.'
            );
        }

        $this->status = WorkflowVersionStatus::Published;
    }

    public function retire(): void
    {
        if ($this->status !== WorkflowVersionStatus::Published) {
            throw new DomainException(
                'Only a published workflow version can be retired.'
            );
        }

        $this->status = WorkflowVersionStatus::Retired;
    }

    /**
     * @param  array<array-key, mixed>  $nodes
     * @param  array<array-key, mixed>  $transitions
     */
    private function setGraph(array $nodes, array $transitions): void
    {
        $graphNodes = [];
        $graphTransitions = [];

        foreach ($nodes as $node) {
            if (! $node instanceof WorkflowNode) {
                throw new InvalidArgumentException(
                    'Every graph item must be a workflow node.'
                );
            }

            $key = $node->id()->toString();

            if (isset($graphNodes[$key])) {
                throw new DomainException(
                    'A workflow graph cannot contain duplicate node identifiers.'
                );
            }

            $graphNodes[$key] = $node;
        }

        foreach ($transitions as $transition) {
            if (! $transition instanceof WorkflowTransition) {
                throw new InvalidArgumentException(
                    'Every graph item must be a workflow transition.'
                );
            }

            $key = $transition->id()->toString();

            if (isset($graphTransitions[$key])) {
                throw new DomainException(
                    'A workflow graph cannot contain duplicate transition identifiers.'
                );
            }

            if (! isset($graphNodes[$transition->sourceNodeId()->toString()])) {
                throw new DomainException(
                    'The transition source node does not exist in this workflow version.'
                );
            }

            if (! isset($graphNodes[$transition->targetNodeId()->toString()])) {
                throw new DomainException(
                    'The transition target node does not exist in this workflow version.'
                );
            }

            $graphTransitions[$key] = $transition;
        }

        $this->nodes = $graphNodes;
        $this->transitions = $graphTransitions;
    }

    private function ensureDraft(): void
    {
        if ($this->status !== WorkflowVersionStatus::Draft) {
            throw new DomainException(
                'A workflow version can only be modified while it is a draft.'
            );
        }
    }
}
