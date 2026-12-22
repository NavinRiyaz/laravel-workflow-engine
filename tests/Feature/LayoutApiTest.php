<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Artisan;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\UseCases\CreateDraftVersion;
use NavinPrakash\LaravelWorkflow\Application\UseCases\SaveDraftGraph;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    $user = new User;
    $user->forceFill(['id' => 42]);
    $this->actingAs($user);
});

/**
 * @return list<string>
 */
function nodeIdsOf(PublicId $versionId): array
{
    $version = app(WorkflowVersionRepository::class)->findById($versionId);

    return array_map(fn ($node): string => $node->id()->toString(), $version?->nodes() ?? []);
}

/**
 * @param  list<string>  $nodeIds
 * @return array<string, mixed>
 */
function layoutFor(array $nodeIds): array
{
    $nodes = [];

    foreach ($nodeIds as $index => $nodeId) {
        $nodes[$nodeId] = ['x' => $index * 200, 'y' => 40];
    }

    return ['nodes' => $nodes, 'viewport' => ['x' => 10, 'y' => -20, 'zoom' => 0.75]];
}

it('returns an empty layout for a version without one', function (): void {
    allowWorkflowAbilities('workflow.view');
    $versionId = publishFirstVersion('licence_application');

    $response = $this->getJson(API."/versions/{$versionId}/layout")->assertOk();

    // Compare the raw JSON: decoding would turn the empty object into [].
    expect($response->getContent())->toBe('{"data":{"nodes":{},"viewport":{"x":0,"y":0,"zoom":1}}}');
});

it('saves a layout on a published version without changing the version', function (): void {
    allowWorkflowAbilities('workflow.view', 'workflow.edit');
    $versionId = publishFirstVersion('licence_application');
    $nodeIds = nodeIdsOf($versionId);
    $revision = $this->getJson(API."/versions/{$versionId}")->json('data.revision');

    $this->putJson(API."/versions/{$versionId}/layout", layoutFor($nodeIds))
        ->assertOk()
        ->assertJsonPath("data.nodes.{$nodeIds[1]}.x", 200);

    $this->getJson(API."/versions/{$versionId}/layout")
        ->assertOk()
        ->assertJsonPath('data.viewport.zoom', 0.75)
        ->assertJsonPath("data.nodes.{$nodeIds[2]}.x", 400);

    $this->getJson(API."/versions/{$versionId}")
        ->assertJsonPath('data.status', 'published')
        ->assertJsonPath('data.revision', $revision);
});

it('replaces the previous layout when saved again', function (): void {
    allowWorkflowAbilities('workflow.view', 'workflow.edit');
    $versionId = publishFirstVersion('licence_application');
    $nodeIds = nodeIdsOf($versionId);

    $this->putJson(API."/versions/{$versionId}/layout", layoutFor($nodeIds))->assertOk();
    $this->putJson(API."/versions/{$versionId}/layout", layoutFor([$nodeIds[0]]))->assertOk();

    expect(array_keys($this->getJson(API."/versions/{$versionId}/layout")->json('data.nodes')))
        ->toBe([$nodeIds[0]]);
});

it('leaves out positions of nodes the draft graph no longer has', function (): void {
    allowWorkflowAbilities('workflow.view', 'workflow.edit');
    publishFirstVersion('licence_application');
    $draft = app(CreateDraftVersion::class)->execute('licence_application');
    $this->putJson(API."/versions/{$draft->id()}/layout", layoutFor(nodeIdsOf($draft->id())))->assertOk();

    app(SaveDraftGraph::class)->execute($draft->id(), 0, designerGraph());

    $response = $this->getJson(API."/versions/{$draft->id()}/layout")->assertOk();

    expect($response->getContent())->toBe('{"data":{"nodes":{},"viewport":{"x":10,"y":-20,"zoom":0.75}}}');
});

it('copies the layout into a new draft under the new node identifiers', function (): void {
    allowWorkflowAbilities('workflow.view', 'workflow.edit');
    $publishedId = publishFirstVersion('licence_application');
    $this->putJson(API."/versions/{$publishedId}/layout", layoutFor(nodeIdsOf($publishedId)))->assertOk();

    $draft = app(CreateDraftVersion::class)->execute('licence_application');
    $draftNodeIds = nodeIdsOf($draft->id());

    $layout = $this->getJson(API."/versions/{$draft->id()}/layout")->assertOk()->json('data');

    expect(array_keys($layout['nodes']))->toBe($draftNodeIds)
        ->and($layout['nodes'][$draftNodeIds[1]])->toBe(['x' => 200, 'y' => 40])
        ->and($layout['viewport'])->toBe(['x' => 10, 'y' => -20, 'zoom' => 0.75]);
});

it('rejects an invalid layout', function (Closure $layout, string $code): void {
    allowWorkflowAbilities('workflow.edit');
    $versionId = publishFirstVersion('licence_application');

    $this->putJson(API."/versions/{$versionId}/layout", $layout(nodeIdsOf($versionId)))
        ->assertUnprocessable()
        ->assertJsonPath('code', $code);
})->with([
    'unknown node' => [fn (array $ids) => layoutFor(['01933b5e-7b00-7000-8000-000000000001']), 'invalid_layout'],
    'non-numeric position' => [fn (array $ids) => ['nodes' => [$ids[0] => ['x' => 'left', 'y' => 0]], 'viewport' => ['x' => 0, 'y' => 0, 'zoom' => 1]], 'invalid_layout'],
    'zero zoom' => [fn (array $ids) => ['nodes' => [], 'viewport' => ['x' => 0, 'y' => 0, 'zoom' => 0]], 'invalid_layout'],
    'missing viewport' => [fn (array $ids) => ['nodes' => []], 'validation_failed'],
]);

it('requires the view and edit gates', function (): void {
    $versionId = publishFirstVersion('licence_application');

    $this->getJson(API."/versions/{$versionId}/layout")->assertForbidden();
    $this->putJson(API."/versions/{$versionId}/layout", layoutFor([]))->assertForbidden();
});

it('reports an unknown version', function (): void {
    allowWorkflowAbilities('workflow.view');

    $this->getJson(API.'/versions/01933b5e-7b00-7000-8000-000000000001/layout')
        ->assertNotFound()
        ->assertJsonPath('code', 'workflow_version_not_found');
});
