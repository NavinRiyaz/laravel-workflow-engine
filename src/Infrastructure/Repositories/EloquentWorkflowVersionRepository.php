<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Repositories;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\DraftVersionAlreadyExists;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\InvalidWorkflowGraph;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowVersionConcurrencyException;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowDefinitionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowVersionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Services\GraphFingerprint;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Services\GraphValidator;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowDefinitionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowNodeModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowTransitionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowVersionModel;

class EloquentWorkflowVersionRepository implements WorkflowVersionRepository
{
    public function __construct(
        private readonly GraphValidator $graphValidator = new GraphValidator,
    ) {}

    public function findById(PublicId $id): ?WorkflowVersion
    {
        $versionModel = WorkflowVersionModel::query()
            ->with([
                'workflowDefinition',
                // Keep the order in which the graph was saved.
                'nodes' => fn ($query) => $query->orderBy('id'),
                'transitions' => fn ($query) => $query->orderBy('id'),
            ])
            ->where('public_id', $id->toString())
            ->first();

        if ($versionModel === null) {
            return null;
        }

        $definitionModel = $versionModel->workflowDefinition;

        if ($definitionModel === null) {
            throw new LogicException(
                'The workflow version references a missing workflow definition.'
            );
        }

        $nodes = [];
        /** @var array<int, PublicId> $nodeIds */
        $nodeIds = [];

        foreach ($versionModel->nodes as $nodeModel) {
            $publicNodeId = PublicId::fromString((string) $nodeModel->public_id);

            $nodes[] = new WorkflowNode(
                $publicNodeId,
                new NodeType((string) $nodeModel->type),
                $nodeModel->configuration ?? [],
            );

            $nodeIds[(int) $nodeModel->getKey()] = $publicNodeId;
        }

        $transitions = [];

        foreach ($versionModel->transitions as $transitionModel) {
            $sourceNodeId = $nodeIds[(int) $transitionModel->source_node_id];
            $targetNodeId = $nodeIds[(int) $transitionModel->target_node_id];

            $transitions[] = new WorkflowTransition(
                PublicId::fromString((string) $transitionModel->public_id),
                $sourceNodeId,
                $targetNodeId,
                TransitionType::from((string) $transitionModel->type),
                $transitionModel->configuration ?? [],
            );
        }

        return WorkflowVersion::reconstitute(
            PublicId::fromString((string) $versionModel->public_id),
            PublicId::fromString(
                (string) $versionModel->workflowDefinition->public_id
            ),
            WorkflowVersionStatus::from((string) $versionModel->status),
            $nodes,
            $transitions,
            (int) $versionModel->revision,
            (int) $versionModel->number,
        );
    }

    public function findLatestForDefinition(PublicId $definitionId): ?WorkflowVersion
    {
        $definitions = (new WorkflowDefinitionModel)->getTable();
        $versions = (new WorkflowVersionModel)->getTable();

        $latestId = WorkflowVersionModel::query()
            ->join($definitions, "{$definitions}.id", '=', "{$versions}.workflow_definition_id")
            ->where("{$definitions}.public_id", $definitionId->toString())
            ->orderByDesc("{$versions}.number")
            ->value("{$versions}.public_id");

        return $latestId === null
            ? null
            : $this->findById(PublicId::fromString((string) $latestId));
    }

    public function save(WorkflowVersion $version): WorkflowVersion
    {
        DB::transaction(function () use ($version): void {
            $existingModel = WorkflowVersionModel::query()
                ->where('public_id', $version->id()->toString())
                ->lockForUpdate()
                ->first();

            if (
                $existingModel !== null
                && (int) $existingModel->revision !== $version->revision()
            ) {
                throw WorkflowVersionConcurrencyException::forVersion(
                    $version->id()->toString()
                );
            }

            $definitionModel = WorkflowDefinitionModel::query()
                ->where(
                    'public_id',
                    $version->workflowDefinitionId()->toString(),
                )
                ->when(
                    $existingModel === null,
                    fn ($query) => $query->lockForUpdate(),
                )
                ->first();

            if ($definitionModel === null) {
                throw new LogicException(
                    'The workflow definition does not exist.'
                );
            }

            // Initial persistence: only Draft versions may be inserted.
            if ($existingModel === null) {
                if ($version->status() !== WorkflowVersionStatus::Draft) {
                    throw new LogicException(
                        'Only a draft workflow version can be initially persisted.'
                    );
                }

                if (
                    WorkflowDefinitionStatus::from((string) $definitionModel->status)
                    !== WorkflowDefinitionStatus::Active
                ) {
                    throw new LogicException(
                        'A retired workflow definition cannot accept new versions.'
                    );
                }

                // The definition row is locked, so the draft check and the
                // next number cannot race with another new version (ADR-077).
                $definitionVersions = WorkflowVersionModel::query()
                    ->where('workflow_definition_id', $definitionModel->getKey());

                if ((clone $definitionVersions)->where('status', WorkflowVersionStatus::Draft->value)->exists()) {
                    throw DraftVersionAlreadyExists::forDefinition(
                        $version->workflowDefinitionId()->toString()
                    );
                }

                $versionModel = WorkflowVersionModel::query()->create([
                    'public_id' => $version->id()->toString(),
                    'workflow_definition_id' => $definitionModel->getKey(),
                    'status' => WorkflowVersionStatus::Draft->value,
                    'number' => (int) $definitionVersions->max('number') + 1,
                ]);

                $this->persistGraph($versionModel, $version);

                return;
            }

            // A version must never be moved to another definition.
            if (
                (int) $existingModel->workflow_definition_id
                !== (int) $definitionModel->getKey()
            ) {
                throw new LogicException(
                    'A workflow version cannot be moved to another definition.'
                );
            }

            $persistedVersion = $this->findById($version->id());

            if ($persistedVersion === null) {
                throw new LogicException(
                    'The persisted workflow version could not be reconstituted.'
                );
            }

            $persistedStatus = $persistedVersion->status();
            $incomingStatus = $version->status();

            // Existing Draft -> updated Draft.
            if (
                $persistedStatus === WorkflowVersionStatus::Draft
                && $incomingStatus === WorkflowVersionStatus::Draft
            ) {
                $this->persistGraph($existingModel, $version, replace: true);

                return;
            }

            // Existing Draft -> Published.
            if (
                $persistedStatus === WorkflowVersionStatus::Draft
                && $incomingStatus === WorkflowVersionStatus::Published
            ) {
                // Independently verify graph validity at the persistence boundary.
                $this->graphValidator->validate($version);

                $this->assertGraphUnchanged($persistedVersion, $version);

                $existingModel->update([
                    'status' => WorkflowVersionStatus::Published->value,
                    'revision' => (int) $existingModel->revision + 1,
                ]);

                return;
            }

            // Existing Published -> Retired.
            if (
                $persistedStatus === WorkflowVersionStatus::Published
                && $incomingStatus === WorkflowVersionStatus::Retired
            ) {
                $this->assertGraphUnchanged($persistedVersion, $version);

                $existingModel->update([
                    'status' => WorkflowVersionStatus::Retired->value,
                    'revision' => (int) $existingModel->revision + 1,
                ]);

                return;
            }

            // Published and Retired versions are immutable.
            if ($persistedStatus !== WorkflowVersionStatus::Draft) {
                throw new LogicException(
                    'A published workflow version cannot be modified.'
                );
            }

            throw new LogicException(
                'The requested workflow version lifecycle transition is invalid.'
            );
        });

        return $this->findById($version->id())
            ?? throw new LogicException(
                'The saved workflow version could not be reconstituted.'
            );
    }

    /**
     * Persist a workflow graph.
     *
     * When replacing an existing draft, transitions are deleted before nodes
     * to respect the graph's foreign-key constraints.
     */
    private function persistGraph(
        WorkflowVersionModel $versionModel,
        WorkflowVersion $version,
        bool $replace = false,
    ): void {
        try {
            $this->insertGraph($versionModel, $version, $replace);
        } catch (UniqueConstraintViolationException $exception) {
            // Node and transition IDs are unique across all versions (ADR-059).
            throw InvalidWorkflowGraph::because(
                'A node or transition identifier is already used by another workflow version.',
                $exception,
            );
        }

        if ($replace) {
            $versionModel->increment('revision');
        }
    }

    private function insertGraph(
        WorkflowVersionModel $versionModel,
        WorkflowVersion $version,
        bool $replace,
    ): void {
        if ($replace) {
            WorkflowTransitionModel::query()
                ->where('workflow_version_id', $versionModel->getKey())
                ->delete();

            WorkflowNodeModel::query()
                ->where('workflow_version_id', $versionModel->getKey())
                ->delete();
        }

        /** @var array<string, int> $nodeIds */
        $nodeIds = [];

        foreach ($version->nodes() as $node) {
            $nodeModel = WorkflowNodeModel::query()->create([
                'public_id' => $node->id()->toString(),
                'workflow_version_id' => $versionModel->getKey(),
                'type' => $node->type()->value(),
                'configuration' => $node->configuration(),
            ]);

            $nodeIds[$node->id()->toString()] = (int) $nodeModel->getKey();
        }

        foreach ($version->transitions() as $transition) {
            $sourceId = $transition->sourceNodeId()->toString();
            $targetId = $transition->targetNodeId()->toString();

            if (! isset($nodeIds[$sourceId], $nodeIds[$targetId])) {
                throw new LogicException(
                    'A transition references a node that was not persisted.'
                );
            }

            WorkflowTransitionModel::query()->create([
                'public_id' => $transition->id()->toString(),
                'workflow_version_id' => $versionModel->getKey(),
                'source_node_id' => $nodeIds[$sourceId],
                'target_node_id' => $nodeIds[$targetId],
                'type' => $transition->type()->value,
                'configuration' => $transition->configuration(),
            ]);
        }
    }

    /**
     * Ensure that a lifecycle transition does not change the workflow graph.
     */
    private function assertGraphUnchanged(
        WorkflowVersion $persistedVersion,
        WorkflowVersion $incomingVersion,
    ): void {
        if (
            ! hash_equals(
                $this->graphFingerprint($persistedVersion),
                $this->graphFingerprint($incomingVersion),
            )
        ) {
            throw new LogicException(
                'A workflow graph cannot be changed during a lifecycle transition.'
            );
        }
    }

    private function graphFingerprint(WorkflowVersion $version): string
    {
        return new GraphFingerprint()->generate($version);
    }
}
