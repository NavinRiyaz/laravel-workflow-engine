<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\UseCases;

use NavinPrakash\LaravelWorkflow\Application\Contracts\IdentifierGenerator;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowDefinitionRepository;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\DraftVersionAlreadyExists;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowDefinitionNotFound;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowDefinitionRetired;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowDefinitionStatus;

/**
 * Start the next version of a workflow (ADR-077): a copy of its latest
 * version with new node and transition IDs, or an empty graph.
 */
final readonly class CreateDraftVersion
{
    public function __construct(
        private WorkflowDefinitionRepository $workflowDefinitions,
        private WorkflowVersionRepository $workflowVersions,
        private IdentifierGenerator $identifiers,
    ) {}

    /**
     * @throws DraftVersionAlreadyExists
     */
    public function execute(string $workflowKey): WorkflowVersion
    {
        $definition = $this->workflowDefinitions->findByKey($workflowKey)
            ?? throw WorkflowDefinitionNotFound::withKey($workflowKey);

        if ($definition->status() === WorkflowDefinitionStatus::Retired) {
            throw WorkflowDefinitionRetired::withKey($workflowKey);
        }

        $draft = new WorkflowVersion($this->identifiers->generate(), $definition->id());
        $latest = $this->workflowVersions->findLatestForDefinition($definition->id());

        if ($latest !== null) {
            $this->copyGraph($latest, $draft);
        }

        return $this->workflowVersions->save($draft);
    }

    private function copyGraph(WorkflowVersion $source, WorkflowVersion $draft): void
    {
        /** @var array<string, PublicId> $newNodeIds */
        $newNodeIds = [];
        $nodes = [];
        $transitions = [];

        foreach ($source->nodes() as $node) {
            $newNodeIds[$node->id()->toString()] = $this->identifiers->generate();

            $nodes[] = new WorkflowNode(
                $newNodeIds[$node->id()->toString()],
                $node->type(),
                $node->configuration(),
            );
        }

        foreach ($source->transitions() as $transition) {
            $transitions[] = new WorkflowTransition(
                $this->identifiers->generate(),
                $newNodeIds[$transition->sourceNodeId()->toString()],
                $newNodeIds[$transition->targetNodeId()->toString()],
                $transition->type(),
                $transition->configuration(),
            );
        }

        $draft->replaceGraph($nodes, $transitions);
    }
}
