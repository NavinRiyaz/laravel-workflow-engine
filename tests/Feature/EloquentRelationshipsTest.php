<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowDefinitionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowVersionModel;

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);
});

it('loads workflow versions belonging to a definition', function (): void {
    $definition = WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => (string) Str::uuid7(),
        'status' => 'active',
    ]);

    $version = WorkflowVersionModel::query()->create([
        'number' => testVersionNumber(),
        'public_id' => (string) Str::uuid7(),
        'workflow_definition_id' => $definition->id,
        'status' => 'draft',
    ]);

    $loadedDefinition = WorkflowDefinitionModel::query()
        ->with('versions')
        ->findOrFail($definition->id);

    expect($loadedDefinition->versions)
        ->toHaveCount(1)
        ->and($loadedDefinition->versions->first()->id)
        ->toBe($version->id);
});

use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowNodeModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowTransitionModel;

it('loads a workflow version with its definition, nodes and transitions', function (): void {
    $definition = WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => (string) Str::uuid7(),
        'status' => 'active',
    ]);

    $version = WorkflowVersionModel::query()->create([
        'number' => testVersionNumber(),
        'public_id' => (string) Str::uuid7(),
        'workflow_definition_id' => $definition->id,
        'status' => 'draft',
    ]);

    $startNode = WorkflowNodeModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $version->id,
        'type' => 'core.start',
        'configuration' => [],
    ]);

    $endNode = WorkflowNodeModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $version->id,
        'type' => 'core.end',
        'configuration' => [],
    ]);

    $transition = WorkflowTransitionModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $version->id,
        'source_node_id' => $startNode->id,
        'target_node_id' => $endNode->id,
        'type' => 'exclusive',
        'configuration' => [],
    ]);

    $loadedVersion = WorkflowVersionModel::query()
        ->with(['workflowDefinition', 'nodes', 'transitions'])
        ->findOrFail($version->id);

    expect($loadedVersion->workflowDefinition->id)
        ->toBe($definition->id)
        ->and($loadedVersion->nodes)
        ->toHaveCount(2)
        ->and($loadedVersion->transitions)
        ->toHaveCount(1)
        ->and($loadedVersion->transitions->first()->id)
        ->toBe($transition->id);
});

it('loads incoming and outgoing transitions for a node', function (): void {
    $definition = WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => (string) Str::uuid7(),
        'status' => 'active',
    ]);

    $version = WorkflowVersionModel::query()->create([
        'number' => testVersionNumber(),
        'public_id' => (string) Str::uuid7(),
        'workflow_definition_id' => $definition->id,
        'status' => 'draft',
    ]);

    $start = WorkflowNodeModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $version->id,
        'type' => 'core.start',
        'configuration' => [],
    ]);

    $middle = WorkflowNodeModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $version->id,
        'type' => 'core.human_task',
        'configuration' => [],
    ]);

    $end = WorkflowNodeModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $version->id,
        'type' => 'core.end',
        'configuration' => [],
    ]);

    $firstTransition = WorkflowTransitionModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $version->id,
        'source_node_id' => $start->id,
        'target_node_id' => $middle->id,
        'type' => 'exclusive',
        'configuration' => [],
    ]);

    $secondTransition = WorkflowTransitionModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $version->id,
        'source_node_id' => $middle->id,
        'target_node_id' => $end->id,
        'type' => 'exclusive',
        'configuration' => [],
    ]);

    $loadedMiddle = WorkflowNodeModel::query()
        ->with(['incomingTransitions', 'outgoingTransitions'])
        ->findOrFail($middle->id);

    expect($loadedMiddle->incomingTransitions)
        ->toHaveCount(1)
        ->and($loadedMiddle->incomingTransitions->first()->id)
        ->toBe($firstTransition->id)
        ->and($loadedMiddle->outgoingTransitions)
        ->toHaveCount(1)
        ->and($loadedMiddle->outgoingTransitions->first()->id)
        ->toBe($secondTransition->id);
});

it('loads source and target nodes for a transition', function (): void {
    $definition = WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => (string) Str::uuid7(),
        'status' => 'active',
    ]);

    $version = WorkflowVersionModel::query()->create([
        'number' => testVersionNumber(),
        'public_id' => (string) Str::uuid7(),
        'workflow_definition_id' => $definition->id,
        'status' => 'draft',
    ]);

    $start = WorkflowNodeModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $version->id,
        'type' => 'core.start',
        'configuration' => [],
    ]);

    $end = WorkflowNodeModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $version->id,
        'type' => 'core.end',
        'configuration' => [],
    ]);

    $transition = WorkflowTransitionModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $version->id,
        'source_node_id' => $start->id,
        'target_node_id' => $end->id,
        'type' => 'exclusive',
        'configuration' => [],
    ]);

    $loadedTransition = WorkflowTransitionModel::query()
        ->with(['sourceNode', 'targetNode'])
        ->findOrFail($transition->id);

    expect($loadedTransition->sourceNode->id)
        ->toBe($start->id)
        ->and($loadedTransition->targetNode->id)
        ->toBe($end->id);
});

it('prevents transitions from referencing nodes in another workflow version', function (): void {
    $definition = WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => (string) Str::uuid7(),
        'status' => 'active',
    ]);

    $firstVersion = WorkflowVersionModel::query()->create([
        'number' => testVersionNumber(),
        'public_id' => (string) Str::uuid7(),
        'workflow_definition_id' => $definition->id,
        'status' => 'draft',
    ]);

    $secondVersion = WorkflowVersionModel::query()->create([
        'number' => testVersionNumber(),
        'public_id' => (string) Str::uuid7(),
        'workflow_definition_id' => $definition->id,
        'status' => 'draft',
    ]);

    $firstNode = WorkflowNodeModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $firstVersion->id,
        'type' => 'core.start',
        'configuration' => [],
    ]);

    $secondNode = WorkflowNodeModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $secondVersion->id,
        'type' => 'core.end',
        'configuration' => [],
    ]);

    expect(fn () => WorkflowTransitionModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $firstVersion->id,
        'source_node_id' => $firstNode->id,
        'target_node_id' => $secondNode->id,
        'type' => 'exclusive',
        'configuration' => [],
    ]))->toThrow(QueryException::class);
});
