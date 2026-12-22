<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Application\Services\ActionHandlerRegistry;
use NavinPrakash\LaravelWorkflow\Application\UseCases\PublishWorkflowVersion;
use NavinPrakash\LaravelWorkflow\Application\UseCases\ValidateWorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowVersionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Services\GraphValidator;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowDefinitionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowNodeModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowVersionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Repositories\EloquentWorkflowVersionRepository;

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);
});

it('persists a published workflow version through the application use case', function (): void {
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());
    $startId = PublicId::fromString((string) Str::uuid7());
    $endId = PublicId::fromString((string) Str::uuid7());

    $definition = WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode(
        $startId,
        NodeType::start(),
        [],
    ));

    $version->addNode(new WorkflowNode(
        $endId,
        NodeType::end(),
        [],
    ));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $endId,
        TransitionType::Exclusive,
        [],
    ));

    $repository = new EloquentWorkflowVersionRepository;

    $repository->save($version);

    $useCase = new PublishWorkflowVersion(
        $repository,
        new ValidateWorkflowVersion($repository, new GraphValidator, new ActionHandlerRegistry),
    );

    $useCase->execute($versionId);

    $persistedVersion = WorkflowVersionModel::query()
        ->where('public_id', $versionId->toString())
        ->firstOrFail();

    expect($persistedVersion->status)
        ->toBe(WorkflowVersionStatus::Published->value);

    expect($repository->findById($versionId)?->status())
        ->toBe(WorkflowVersionStatus::Published);
});

it('rejects changes to an already published workflow graph', function (): void {
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());
    $startId = PublicId::fromString((string) Str::uuid7());
    $endId = PublicId::fromString((string) Str::uuid7());

    $definition = WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode(
        $startId,
        NodeType::start(),
        [],
    ));

    $version->addNode(new WorkflowNode(
        $endId,
        NodeType::end(),
        [],
    ));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $endId,
        TransitionType::Exclusive,
        [],
    ));

    $repository = new EloquentWorkflowVersionRepository;

    // Persist the complete graph as a draft.
    $repository->save($version);

    // Isolate this test from the publication persistence implementation.
    WorkflowVersionModel::query()
        ->where('public_id', $versionId->toString())
        ->update(['status' => 'published']);

    // Reconstitute a published aggregate with a modified graph.
    $modifiedVersion = WorkflowVersion::reconstitute(
        $versionId,
        $definitionId,
        WorkflowVersionStatus::Published,
        [
            new WorkflowNode(
                $startId,
                NodeType::start(),
                ['label' => 'Tampered start node'],
            ),
            new WorkflowNode(
                $endId,
                NodeType::end(),
                [],
            ),
        ],
        $version->transitions(),
    );

    expect(fn () => $repository->save($modifiedVersion))
        ->toThrow(
            LogicException::class,
            'A published workflow version cannot be modified.',
        );

    // Confirm that the original persisted graph remains unchanged.
    $persistedStartNode = WorkflowNodeModel::query()
        ->where('public_id', $startId->toString())
        ->firstOrFail();

    expect($persistedStartNode->configuration)->toBe([]);
});

it('persists a retired workflow version through its lifecycle', function (): void {
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());
    $startId = PublicId::fromString((string) Str::uuid7());
    $endId = PublicId::fromString((string) Str::uuid7());

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode(
        $startId,
        NodeType::start(),
        [],
    ));

    $version->addNode(new WorkflowNode(
        $endId,
        NodeType::end(),
        [],
    ));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $endId,
        TransitionType::Exclusive,
        [],
    ));

    $repository = new EloquentWorkflowVersionRepository;

    // Persist the initial draft.
    $version = $repository->save($version);

    // Publish the workflow.
    $validator = new GraphValidator;
    $version->publish($validator->validate($version));

    $version = $repository->save($version);

    expect($version->revision())->toBe(1);

    // Retire the published workflow.
    $version->retire();

    $version = $repository->save($version);

    expect($version->revision())->toBe(2);

    $persistedVersion = WorkflowVersionModel::query()
        ->where('public_id', $versionId->toString())
        ->firstOrFail();

    expect($persistedVersion->status)
        ->toBe('retired');

    $restoredVersion = $repository->findById($versionId);

    expect($restoredVersion)
        ->not->toBeNull()
        ->and($restoredVersion->status())
        ->toBe(WorkflowVersionStatus::Retired)
        ->and($restoredVersion->nodes())
        ->toHaveCount(2)
        ->and($restoredVersion->transitions())
        ->toHaveCount(1);
});

it('rejects modifications to a retired workflow graph', function (): void {
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());
    $startId = PublicId::fromString((string) Str::uuid7());
    $endId = PublicId::fromString((string) Str::uuid7());

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode(
        $startId,
        NodeType::start(),
        [],
    ));

    $version->addNode(new WorkflowNode(
        $endId,
        NodeType::end(),
        [],
    ));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $endId,
        TransitionType::Exclusive,
        [],
    ));

    $repository = new EloquentWorkflowVersionRepository;

    $version = $repository->save($version);

    $validator = new GraphValidator;
    $version->publish($validator->validate($version));
    $version = $repository->save($version);

    $version->retire();
    $version = $repository->save($version);

    // Attempt to reconstitute the retired aggregate with a modified graph.
    $modifiedVersion = WorkflowVersion::reconstitute(
        $versionId,
        $definitionId,
        WorkflowVersionStatus::Retired,
        [
            new WorkflowNode(
                $startId,
                NodeType::start(),
                ['label' => 'Tampered'],
            ),
            new WorkflowNode(
                $endId,
                NodeType::end(),
                [],
            ),
        ],
        $version->transitions(),
        $version->revision(),
    );

    expect(fn () => $repository->save($modifiedVersion))
        ->toThrow(
            LogicException::class,
            'A published workflow version cannot be modified.',
        );

    $persistedVersion = $repository->findById($versionId);

    expect($persistedVersion)
        ->not->toBeNull()
        ->and($persistedVersion->status())
        ->toBe(WorkflowVersionStatus::Retired)
        ->and($persistedVersion->node($startId)?->configuration())
        ->toBe([]);
});

it('does not allow a retired workflow version to be published again', function (): void {
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());
    $startId = PublicId::fromString((string) Str::uuid7());
    $endId = PublicId::fromString((string) Str::uuid7());

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode(
        $startId,
        NodeType::start(),
        [],
    ));

    $version->addNode(new WorkflowNode(
        $endId,
        NodeType::end(),
        [],
    ));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $endId,
        TransitionType::Exclusive,
        [],
    ));

    $repository = new EloquentWorkflowVersionRepository;

    $version = $repository->save($version);

    $validator = new GraphValidator;
    $version->publish($validator->validate($version));
    $version = $repository->save($version);

    $version->retire();
    $version = $repository->save($version);

    $retiredVersion = $repository->findById($versionId);

    expect($retiredVersion)->not->toBeNull();

    $attemptedRevival = WorkflowVersion::reconstitute(
        $versionId,
        $definitionId,
        WorkflowVersionStatus::Published,
        $retiredVersion->nodes(),
        $retiredVersion->transitions(),
        $retiredVersion->revision(),
    );

    expect(fn () => $repository->save($attemptedRevival))
        ->toThrow(
            LogicException::class,
            'A published workflow version cannot be modified.',
        );

    expect($repository->findById($versionId)?->status())
        ->toBe(WorkflowVersionStatus::Retired);
});

it('rejects publishing an invalid graph without domain validation', function (): void {
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $draft = new WorkflowVersion($versionId, $definitionId);

    $repository = new EloquentWorkflowVersionRepository;

    // Persist an empty draft graph.
    $repository->save($draft);

    // Attempt to bypass GraphValidator and directly reconstitute as Published.
    $forgedPublishedVersion = WorkflowVersion::reconstitute(
        $versionId,
        $definitionId,
        WorkflowVersionStatus::Published,
    );

    expect(fn () => $repository->save($forgedPublishedVersion))
        ->toThrow(LogicException::class);

    expect($repository->findById($versionId)?->status())
        ->toBe(WorkflowVersionStatus::Draft);
});
