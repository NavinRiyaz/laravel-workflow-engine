<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowCatalog;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowDefinitionRepository;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ActionHandlerNotFound;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\DraftVersionAlreadyExists;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\InvalidWorkflowGraph;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowDefinitionNotFound;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowDefinitionRetired;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowKeyAlreadyExists;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowVersionConcurrencyException;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowVersionNotDraft;
use NavinPrakash\LaravelWorkflow\Application\UseCases\CreateDraftVersion;
use NavinPrakash\LaravelWorkflow\Application\UseCases\CreateWorkflowDefinition;
use NavinPrakash\LaravelWorkflow\Application\UseCases\PublishWorkflowVersion;
use NavinPrakash\LaravelWorkflow\Application\UseCases\SaveDraftGraph;
use NavinPrakash\LaravelWorkflow\Application\UseCases\ValidateWorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowDefinition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowDefinitionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowVersionStatus;

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);
});

/**
 * Create a workflow and publish a first version with the designer graph.
 */
function publishFirstVersion(string $key): PublicId
{
    app(CreateWorkflowDefinition::class)->execute($key, 'Licence application');

    $draft = app(CreateDraftVersion::class)->execute($key);
    app(SaveDraftGraph::class)->execute($draft->id(), 0, designerGraph());
    app(PublishWorkflowVersion::class)->execute($draft->id());

    return $draft->id();
}

it('creates a workflow with a unique key', function (): void {
    $created = app(CreateWorkflowDefinition::class)->execute('licence_application', 'Licence application');
    $stored = app(WorkflowDefinitionRepository::class)->findByKey('licence_application');

    expect($stored?->id()->equals($created->id()))->toBeTrue()
        ->and($stored?->name())->toBe('Licence application')
        ->and($stored?->status())->toBe(WorkflowDefinitionStatus::Active)
        ->and(fn () => app(CreateWorkflowDefinition::class)->execute('licence_application', 'Another'))
        ->toThrow(WorkflowKeyAlreadyExists::class, 'A workflow with the key [licence_application] already exists.');
});

it('starts the first draft empty and numbers it 1', function (): void {
    app(CreateWorkflowDefinition::class)->execute('licence_application', 'Licence application');

    $draft = app(CreateDraftVersion::class)->execute('licence_application');

    expect($draft->number())->toBe(1)
        ->and($draft->status())->toBe(WorkflowVersionStatus::Draft)
        ->and($draft->nodes())->toBe([]);
});

it('starts the next draft as a copy of the latest version with new identifiers', function (): void {
    $firstId = publishFirstVersion('licence_application');
    $first = app(WorkflowVersionRepository::class)->findById($firstId);

    $draft = app(CreateDraftVersion::class)->execute('licence_application');

    $ids = fn ($version): array => array_map(fn ($item): string => $item->id()->toString(), [...$version->nodes(), ...$version->transitions()]);
    $types = fn ($version): array => array_map(fn ($node): string => $node->type()->value(), $version->nodes());

    expect($draft->number())->toBe(2)
        ->and($types($draft))->toBe($types($first))
        ->and($draft->transitions())->toHaveCount(3)
        ->and(array_intersect($ids($draft), $ids($first)))->toBe([])
        ->and(fn () => app(ValidateWorkflowVersion::class)->execute($draft->id()))->not->toThrow(Throwable::class);
});

it('allows only one draft per workflow at a time', function (): void {
    app(CreateWorkflowDefinition::class)->execute('licence_application', 'Licence application');
    app(CreateDraftVersion::class)->execute('licence_application');

    expect(fn () => app(CreateDraftVersion::class)->execute('licence_application'))
        ->toThrow(DraftVersionAlreadyExists::class);
});

it('refuses a draft for an unknown or retired workflow', function (): void {
    $definition = app(CreateWorkflowDefinition::class)->execute('licence_application', 'Licence application');
    $definition->retire();
    app(WorkflowDefinitionRepository::class)->save($definition);

    expect(fn () => app(CreateDraftVersion::class)->execute('unknown_workflow'))
        ->toThrow(WorkflowDefinitionNotFound::class)
        ->and(fn () => app(CreateDraftVersion::class)->execute('licence_application'))
        ->toThrow(WorkflowDefinitionRetired::class);
});

it('saves a whole draft graph and increments its revision', function (): void {
    app(CreateWorkflowDefinition::class)->execute('licence_application', 'Licence application');
    $draft = app(CreateDraftVersion::class)->execute('licence_application');

    $saved = app(SaveDraftGraph::class)->execute($draft->id(), 0, designerGraph());
    $savedAgain = app(SaveDraftGraph::class)->execute($draft->id(), 1, designerGraph());

    expect($saved->revision())->toBe(1)
        ->and($saved->nodes())->toHaveCount(3)
        ->and($savedAgain->revision())->toBe(2)
        ->and($savedAgain->transitions())->toHaveCount(3);
});

it('rejects a draft graph saved from a stale revision', function (): void {
    app(CreateWorkflowDefinition::class)->execute('licence_application', 'Licence application');
    $draft = app(CreateDraftVersion::class)->execute('licence_application');
    app(SaveDraftGraph::class)->execute($draft->id(), 0, designerGraph());

    expect(fn () => app(SaveDraftGraph::class)->execute($draft->id(), 0, designerGraph()))
        ->toThrow(WorkflowVersionConcurrencyException::class)
        ->and(app(WorkflowVersionRepository::class)->findById($draft->id())?->revision())->toBe(1);
});

it('does not change a published version', function (): void {
    $versionId = publishFirstVersion('licence_application');

    expect(fn () => app(SaveDraftGraph::class)->execute($versionId, 1, designerGraph()))
        ->toThrow(WorkflowVersionNotDraft::class)
        ->and(fn () => app(PublishWorkflowVersion::class)->execute($versionId))
        ->toThrow(WorkflowVersionNotDraft::class);
});

it('explains why a draft graph cannot be saved', function (array $graph, string $message): void {
    app(CreateWorkflowDefinition::class)->execute('licence_application', 'Licence application');
    $draft = app(CreateDraftVersion::class)->execute('licence_application');

    expect(fn () => app(SaveDraftGraph::class)->execute($draft->id(), 0, $graph))
        ->toThrow(InvalidWorkflowGraph::class, $message)
        ->and(app(WorkflowVersionRepository::class)->findById($draft->id())?->revision())->toBe(0);
})->with([
    'nodes not a list' => [['nodes' => ['a' => []], 'transitions' => []], 'The graph "nodes" must be a list.'],
    'node not an object' => [['nodes' => ['core.start'], 'transitions' => []], 'Every node must be an object.'],
    'node without an id' => [['nodes' => [['type' => 'core.start']], 'transitions' => []], 'Every node needs a "id" string.'],
    'unknown node type' => [['nodes' => [['id' => '01933b5e-7b00-7000-8000-000000000001', 'type' => 'custom.task']], 'transitions' => []], 'The workflow node type "custom.task" is not supported.'],
    'unknown transition type' => [[
        'nodes' => [['id' => '01933b5e-7b00-7000-8000-000000000001', 'type' => 'core.start']],
        'transitions' => [['id' => '01933b5e-7b00-7000-8000-000000000002', 'source' => '01933b5e-7b00-7000-8000-000000000001', 'target' => '01933b5e-7b00-7000-8000-000000000001', 'type' => 'jump']],
    ], 'The transition type "jump" is not supported.'],
    'transition to a missing node' => [[
        'nodes' => [['id' => '01933b5e-7b00-7000-8000-000000000001', 'type' => 'core.start']],
        'transitions' => [['id' => '01933b5e-7b00-7000-8000-000000000002', 'source' => '01933b5e-7b00-7000-8000-000000000001', 'target' => '01933b5e-7b00-7000-8000-000000000003', 'type' => 'exclusive']],
    ], 'The transition target node does not exist in this workflow version.'],
]);

it('rejects a draft graph that reuses identifiers of another version', function (): void {
    $firstId = publishFirstVersion('licence_application');
    $first = app(WorkflowVersionRepository::class)->findById($firstId);
    $draft = app(CreateDraftVersion::class)->execute('licence_application');

    $graph = designerGraph();
    $graph['nodes'][0]['id'] = $first?->nodes()[0]->id()->toString();
    $graph['transitions'][0]['source'] = $graph['nodes'][0]['id'];

    expect(fn () => app(SaveDraftGraph::class)->execute($draft->id(), 0, $graph))
        ->toThrow(InvalidWorkflowGraph::class, 'A node or transition identifier is already used by another workflow version.');
});

it('validates a draft without publishing it', function (): void {
    app(CreateWorkflowDefinition::class)->execute('licence_application', 'Licence application');
    $draft = app(CreateDraftVersion::class)->execute('licence_application');

    expect(fn () => app(ValidateWorkflowVersion::class)->execute($draft->id()))
        ->toThrow(InvalidWorkflowGraph::class);

    app(SaveDraftGraph::class)->execute($draft->id(), 0, designerGraph());
    app(ValidateWorkflowVersion::class)->execute($draft->id());

    expect(app(WorkflowVersionRepository::class)->findById($draft->id())?->status())
        ->toBe(WorkflowVersionStatus::Draft);
});

it('reports an unregistered action when validating', function (): void {
    app(CreateWorkflowDefinition::class)->execute('licence_application', 'Licence application');
    $draft = app(CreateDraftVersion::class)->execute('licence_application');

    $graph = designerGraph();
    $graph['nodes'][1] = ['id' => $graph['nodes'][1]['id'], 'type' => 'core.action', 'configuration' => ['action' => 'documents.generate']];
    $graph['transitions'] = [$graph['transitions'][0], [
        'id' => (string) Str::uuid7(), 'source' => $graph['nodes'][1]['id'], 'target' => $graph['nodes'][2]['id'], 'type' => 'exclusive',
    ]];
    app(SaveDraftGraph::class)->execute($draft->id(), 0, $graph);

    expect(fn () => app(ValidateWorkflowVersion::class)->execute($draft->id()))
        ->toThrow(ActionHandlerNotFound::class);
});

it('lists workflows oldest first with a cursor and versions newest first', function (): void {
    publishFirstVersion('licence_application');
    app(CreateDraftVersion::class)->execute('licence_application');
    app(CreateWorkflowDefinition::class)->execute('permit_renewal', 'Permit renewal');
    app(CreateWorkflowDefinition::class)->execute('complaint', 'Complaint');

    $catalog = app(WorkflowCatalog::class);
    $firstPage = $catalog->workflows(limit: 2);
    $secondPage = $catalog->workflows(limit: 2, after: $firstPage[1]->id());
    $keys = fn (array $page): array => array_map(fn (WorkflowDefinition $definition): string => $definition->key(), $page);

    $definition = app(WorkflowDefinitionRepository::class)->findByKey('licence_application');
    $versions = $catalog->versionsOf($definition->id());

    expect($keys($firstPage))->toBe(['licence_application', 'permit_renewal'])
        ->and($keys($secondPage))->toBe(['complaint'])
        ->and(array_map(fn ($version): int => $version->number(), $versions))->toBe([2, 1])
        ->and($versions[1]->status())->toBe(WorkflowVersionStatus::Published)
        ->and($versions[1]->revision())->toBe(2)
        ->and($versions[0]->createdAt()->getTimezone()->getName())->toBe('UTC');
});
