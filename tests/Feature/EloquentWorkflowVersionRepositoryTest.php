<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\InvalidWorkflowGraph;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowVersionConcurrencyException;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowVersionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowDefinitionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowNodeModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowTransitionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowVersionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Repositories\EloquentWorkflowVersionRepository;

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);
});

it('reconstitutes a workflow version with its nodes and transitions', function (): void {
    $definitionPublicId = (string) Str::uuid7();
    $versionPublicId = (string) Str::uuid7();
    $startPublicId = (string) Str::uuid7();
    $endPublicId = (string) Str::uuid7();
    $transitionPublicId = (string) Str::uuid7();

    $definition = WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionPublicId,
        'status' => 'active',
    ]);

    $version = WorkflowVersionModel::query()->create([
        'number' => testVersionNumber(),
        'public_id' => $versionPublicId,
        'workflow_definition_id' => $definition->id,
        'status' => 'draft',
        'revision' => 7,
    ]);

    $startNode = WorkflowNodeModel::query()->create([
        'public_id' => $startPublicId,
        'workflow_version_id' => $version->id,
        'type' => 'core.start',
        'configuration' => ['label' => 'Start'],
    ]);

    $endNode = WorkflowNodeModel::query()->create([
        'public_id' => $endPublicId,
        'workflow_version_id' => $version->id,
        'type' => 'core.end',
        'configuration' => ['label' => 'End'],
    ]);

    WorkflowTransitionModel::query()->create([
        'public_id' => $transitionPublicId,
        'workflow_version_id' => $version->id,
        'source_node_id' => $startNode->id,
        'target_node_id' => $endNode->id,
        'type' => 'exclusive',
        'configuration' => ['label' => 'Continue'],
    ]);

    $repository = new EloquentWorkflowVersionRepository;

    $result = $repository->findById(
        PublicId::fromString($versionPublicId)
    );

    expect($result)
        ->not->toBeNull()
        ->and($result->id()->toString())
        ->toBe($versionPublicId)
        ->and($result->workflowDefinitionId()->toString())
        ->toBe($definitionPublicId)
        ->and($result->status())
        ->toBe(WorkflowVersionStatus::Draft)
        ->and($result->nodes())
        ->toHaveCount(2)
        ->and($result->transitions())
        ->toHaveCount(1)
        ->and($result->revision())
        ->toBe(7);

    $restoredStartNode = $result->node(
        PublicId::fromString($startPublicId)
    );

    $restoredEndNode = $result->node(
        PublicId::fromString($endPublicId)
    );

    expect($restoredStartNode)
        ->not->toBeNull()
        ->and($restoredStartNode->type()->value())
        ->toBe('core.start')
        ->and($restoredStartNode->configuration())
        ->toBe(['label' => 'Start'])
        ->and($restoredEndNode)
        ->not->toBeNull()
        ->and($restoredEndNode->type()->value())
        ->toBe('core.end');

    $restoredTransition = $result->transition(
        PublicId::fromString($transitionPublicId)
    );

    expect($restoredTransition)
        ->not->toBeNull()
        ->and($restoredTransition->sourceNodeId()->toString())
        ->toBe($startPublicId)
        ->and($restoredTransition->targetNodeId()->toString())
        ->toBe($endPublicId)
        ->and($restoredTransition->configuration())
        ->toBe(['label' => 'Continue']);
});

it('returns null when the workflow version does not exist', function (): void {
    $repository = new EloquentWorkflowVersionRepository;

    $result = $repository->findById(
        PublicId::fromString((string) Str::uuid7())
    );

    expect($result)->toBeNull();
});

it('persists a workflow version with its nodes and transitions', function (): void {
    $definitionPublicId = PublicId::fromString((string) Str::uuid7());
    $versionPublicId = PublicId::fromString((string) Str::uuid7());
    $startNodePublicId = PublicId::fromString((string) Str::uuid7());
    $endNodePublicId = PublicId::fromString((string) Str::uuid7());
    $transitionPublicId = PublicId::fromString((string) Str::uuid7());

    $definition = WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionPublicId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion(
        $versionPublicId,
        $definitionPublicId,
    );

    $startNode = new WorkflowNode(
        $startNodePublicId,
        NodeType::start(),
        ['label' => 'Start'],
    );

    $endNode = new WorkflowNode(
        $endNodePublicId,
        NodeType::end(),
        ['label' => 'End'],
    );

    $version->addNode($startNode);
    $version->addNode($endNode);

    $version->addTransition(new WorkflowTransition(
        $transitionPublicId,
        $startNodePublicId,
        $endNodePublicId,
        TransitionType::Exclusive,
        ['label' => 'Continue'],
    ));

    $repository = new EloquentWorkflowVersionRepository;

    $savedVersion = $repository->save($version);

    $persistedVersion = WorkflowVersionModel::query()
        ->where('public_id', $versionPublicId->toString())
        ->first();

    expect($persistedVersion)
        ->not->toBeNull()
        ->and($persistedVersion->status)
        ->toBe('draft')
        ->and($persistedVersion->nodes)
        ->toHaveCount(2)
        ->and($persistedVersion->transitions)
        ->toHaveCount(1)
        ->and($persistedVersion->revision)
        ->toBe(0);

    $restoredVersion = $repository->findById($versionPublicId);

    expect($restoredVersion)
        ->not->toBeNull()
        ->and($restoredVersion->nodes())
        ->toHaveCount(2)
        ->and($restoredVersion->transitions())
        ->toHaveCount(1)
        ->and($restoredVersion->revision())
        ->toBe(0)
        ->and($savedVersion->revision())
        ->toBe(0);
});

it('rolls back the entire workflow graph when node persistence fails', function (): void {
    $definitionPublicId = PublicId::fromString((string) Str::uuid7());

    $definition = WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionPublicId->toString(),
        'status' => 'active',
    ]);

    $existingVersion = WorkflowVersionModel::query()->create([
        'number' => testVersionNumber(),
        'public_id' => (string) Str::uuid7(),
        'workflow_definition_id' => $definition->id,
        // Published, so the new draft below is allowed (ADR-077).
        'status' => 'published',
    ]);

    $duplicateNodePublicId = (string) Str::uuid7();

    WorkflowNodeModel::query()->create([
        'public_id' => $duplicateNodePublicId,
        'workflow_version_id' => $existingVersion->id,
        'type' => 'core.start',
        'configuration' => [],
    ]);

    $newVersion = new WorkflowVersion(
        PublicId::fromString((string) Str::uuid7()),
        $definitionPublicId,
    );

    $newVersion->addNode(new WorkflowNode(
        PublicId::fromString($duplicateNodePublicId),
        NodeType::start(),
        [],
    ));

    $newVersion->addNode(new WorkflowNode(
        PublicId::fromString((string) Str::uuid7()),
        NodeType::end(),
        [],
    ));

    $repository = new EloquentWorkflowVersionRepository;

    expect(fn () => $repository->save($newVersion))
        ->toThrow(InvalidWorkflowGraph::class);

    expect(WorkflowVersionModel::query()->count())
        ->toBe(1)
        ->and(WorkflowNodeModel::query()->count())
        ->toBe(1)
        ->and(WorkflowTransitionModel::query()->count())
        ->toBe(0)
        ->and(
            WorkflowVersionModel::query()
                ->where('public_id', $newVersion->id()->toString())
                ->exists()
        )
        ->toBeFalse();
});

it('rejects saving a workflow version when its definition does not exist', function (): void {
    $version = new WorkflowVersion(
        PublicId::fromString((string) Str::uuid7()),
        PublicId::fromString((string) Str::uuid7()),
    );

    $repository = new EloquentWorkflowVersionRepository;

    expect(fn () => $repository->save($version))
        ->toThrow(LogicException::class, 'The workflow definition does not exist.');

    expect(WorkflowVersionModel::query()->count())->toBe(0)
        ->and(WorkflowNodeModel::query()->count())->toBe(0)
        ->and(WorkflowTransitionModel::query()->count())->toBe(0);
});

it('updates an existing draft workflow version with the same public identifier', function (): void {
    $definitionPublicId = PublicId::fromString((string) Str::uuid7());
    $versionPublicId = PublicId::fromString((string) Str::uuid7());
    $startNodePublicId = PublicId::fromString((string) Str::uuid7());
    $endNodePublicId = PublicId::fromString((string) Str::uuid7());

    $definition = WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionPublicId->toString(),
        'status' => 'active',
    ]);

    WorkflowVersionModel::query()->create([
        'number' => testVersionNumber(),
        'public_id' => $versionPublicId->toString(),
        'workflow_definition_id' => $definition->id,
        'status' => 'draft',
    ]);

    $version = new WorkflowVersion(
        $versionPublicId,
        $definitionPublicId,
    );

    $version->addNode(new WorkflowNode(
        $startNodePublicId,
        NodeType::start(),
        ['label' => 'Updated Start'],
    ));

    $version->addNode(new WorkflowNode(
        $endNodePublicId,
        NodeType::end(),
        ['label' => 'Updated End'],
    ));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startNodePublicId,
        $endNodePublicId,
        TransitionType::Exclusive,
        [],
    ));

    $repository = new EloquentWorkflowVersionRepository;

    $savedVersion = $repository->save($version);

    $persistedVersion = WorkflowVersionModel::query()
        ->where('public_id', $versionPublicId->toString())
        ->firstOrFail();

    expect(WorkflowVersionModel::query()->count())
        ->toBe(1)
        ->and($persistedVersion->status)
        ->toBe('draft')
        ->and($persistedVersion->nodes)
        ->toHaveCount(2)
        ->and($persistedVersion->transitions)
        ->toHaveCount(1)
        ->and($persistedVersion->revision)
        ->toBe(1);

    $restoredVersion = $repository->findById($versionPublicId);

    expect($restoredVersion)
        ->not->toBeNull()
        ->and($restoredVersion->nodes())
        ->toHaveCount(2)
        ->and($restoredVersion->transitions())
        ->toHaveCount(1)
        ->and($restoredVersion->revision())
        ->toBe(1)
        ->and($savedVersion->revision())
        ->toBe(1);
});

it('rejects saving a workflow version that is not in draft status', function (): void {
    $definitionPublicId = PublicId::fromString((string) Str::uuid7());

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionPublicId->toString(),
        'status' => 'active',
    ]);

    foreach ([
        WorkflowVersionStatus::Published,
        WorkflowVersionStatus::Retired,
    ] as $status) {
        $version = WorkflowVersion::reconstitute(
            PublicId::fromString((string) Str::uuid7()),
            $definitionPublicId,
            $status,
        );

        expect(fn () => (new EloquentWorkflowVersionRepository)->save($version))
            ->toThrow(
                LogicException::class,
                'Only a draft workflow version can be initially persisted.',
            );
    }

    expect(WorkflowVersionModel::query()->count())->toBe(0);
});

it('rejects creating a workflow version under a retired definition', function (): void {
    $definitionPublicId = PublicId::fromString((string) Str::uuid7());

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionPublicId->toString(),
        'status' => 'retired',
    ]);

    $version = new WorkflowVersion(
        PublicId::fromString((string) Str::uuid7()),
        $definitionPublicId,
    );

    $repository = new EloquentWorkflowVersionRepository;

    expect(fn () => $repository->save($version))
        ->toThrow(
            LogicException::class,
            'A retired workflow definition cannot accept new versions.',
        );

    expect(WorkflowVersionModel::query()->count())->toBe(0);
});

it('rejects saving a stale workflow version without overwriting newer changes', function (): void {
    $definitionPublicId = PublicId::fromString((string) Str::uuid7());
    $versionPublicId = PublicId::fromString((string) Str::uuid7());

    $definition = WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionPublicId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion(
        $versionPublicId,
        $definitionPublicId,
    );

    $repository = new EloquentWorkflowVersionRepository;

    // Initially persist the workflow at revision zero.
    $repository->save($version);

    // Simulate two users loading the same revision.
    $userAVersion = $repository->findById($versionPublicId);
    $userBVersion = $repository->findById($versionPublicId);

    expect($userAVersion)->not->toBeNull()
        ->and($userBVersion)->not->toBeNull()
        ->and($userAVersion->revision())->toBe(0)
        ->and($userBVersion->revision())->toBe(0);

    // User A adds a node and saves revision one.
    $userAVersion->addNode(new WorkflowNode(
        PublicId::fromString((string) Str::uuid7()),
        NodeType::start(),
        [],
    ));

    $repository->save($userAVersion);

    // User B attempts to save the stale revision zero.
    expect(fn () => $repository->save($userBVersion))
        ->toThrow(WorkflowVersionConcurrencyException::class);

    // User A's changes must remain intact.
    $persistedVersion = WorkflowVersionModel::query()
        ->where('public_id', $versionPublicId->toString())
        ->firstOrFail();

    expect($persistedVersion->revision)->toBe(1)
        ->and($persistedVersion->nodes)->toHaveCount(1);
});

it('rolls back an existing draft graph replacement when node persistence fails', function (): void {
    $definitionPublicId = PublicId::fromString((string) Str::uuid7());

    $definition = WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionPublicId->toString(),
        'status' => 'active',
    ]);

    $targetVersionPublicId = PublicId::fromString((string) Str::uuid7());

    $targetVersion = WorkflowVersionModel::query()->create([
        'number' => testVersionNumber(),
        'public_id' => $targetVersionPublicId->toString(),
        'workflow_definition_id' => $definition->id,
        'status' => 'draft',
    ]);

    $originalNodePublicId = (string) Str::uuid7();

    WorkflowNodeModel::query()->create([
        'public_id' => $originalNodePublicId,
        'workflow_version_id' => $targetVersion->id,
        'type' => 'core.start',
        'configuration' => ['original' => true],
    ]);

    // Another version owns this public ID, causing a unique constraint failure.
    $collisionVersion = WorkflowVersionModel::query()->create([
        'number' => testVersionNumber(),
        'public_id' => (string) Str::uuid7(),
        'workflow_definition_id' => $definition->id,
        'status' => 'draft',
    ]);

    $duplicateNodePublicId = (string) Str::uuid7();

    WorkflowNodeModel::query()->create([
        'public_id' => $duplicateNodePublicId,
        'workflow_version_id' => $collisionVersion->id,
        'type' => 'core.start',
        'configuration' => [],
    ]);

    $replacementVersion = WorkflowVersion::reconstitute(
        $targetVersionPublicId,
        $definitionPublicId,
        WorkflowVersionStatus::Draft,
        [
            new WorkflowNode(
                PublicId::fromString($duplicateNodePublicId),
                NodeType::start(),
                [],
            ),
        ],
        [],
        0,
    );

    $repository = new EloquentWorkflowVersionRepository;

    expect(fn () => $repository->save($replacementVersion))
        ->toThrow(InvalidWorkflowGraph::class);

    $persistedTargetVersion = WorkflowVersionModel::query()
        ->where('public_id', $targetVersionPublicId->toString())
        ->firstOrFail();

    expect((int) $persistedTargetVersion->revision)
        ->toBe(0)
        ->and(
            WorkflowNodeModel::query()
                ->where('workflow_version_id', $targetVersion->id)
                ->count()
        )
        ->toBe(1)
        ->and(
            WorkflowNodeModel::query()
                ->where('workflow_version_id', $targetVersion->id)
                ->where('public_id', $originalNodePublicId)
                ->exists()
        )
        ->toBeTrue()
        ->and(
            WorkflowNodeModel::query()
                ->where('workflow_version_id', $targetVersion->id)
                ->where('public_id', $duplicateNodePublicId)
                ->exists()
        )
        ->toBeFalse()
        ->and(
            WorkflowNodeModel::query()
                ->where('workflow_version_id', $collisionVersion->id)
                ->where('public_id', $duplicateNodePublicId)
                ->exists()
        )
        ->toBeTrue();
});
