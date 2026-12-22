<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use NavinPrakash\LaravelWorkflow\LaravelWorkflowServiceProvider;

const API = '/api/workflow/v1';

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    $user = new User;
    $user->forceFill(['id' => 42]);
    $this->user = $user;
});

function allowWorkflowAbilities(string ...$abilities): void
{
    foreach ($abilities as $ability) {
        Gate::define($ability, fn (): bool => true);
    }
}

it('builds, validates and publishes a workflow through the API', function (): void {
    allowWorkflowAbilities('workflow.view', 'workflow.edit', 'workflow.publish');
    $this->actingAs($this->user);

    $this->postJson(API.'/workflows', ['key' => 'licence_application', 'name' => 'Licence application'])
        ->assertCreated()
        ->assertJsonPath('data.key', 'licence_application')
        ->assertJsonPath('data.status', 'active');

    $draft = $this->postJson(API.'/workflows/licence_application/versions')
        ->assertCreated()
        ->assertJsonPath('data.number', 1)
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.revision', 0)
        ->json('data');

    $graph = designerGraph();

    $saved = $this->putJson(API."/versions/{$draft['id']}/graph", ['revision' => 0, ...$graph])
        ->assertOk()
        ->assertJsonPath('data.revision', 1)
        ->assertJsonCount(3, 'data.nodes')
        ->json('data');

    $this->postJson(API."/versions/{$draft['id']}/validate")
        ->assertOk()
        ->assertExactJson(['data' => ['valid' => true]]);

    $this->postJson(API."/versions/{$draft['id']}/publish")
        ->assertOk()
        ->assertJsonPath('data.status', 'published');

    $this->getJson(API."/versions/{$draft['id']}")
        ->assertOk()
        ->assertJsonPath('data.workflow_id', $saved['workflow_id'])
        ->assertJsonPath('data.nodes.0.id', $graph['nodes'][0]['id'])
        ->assertJsonPath('data.transitions.1.configuration.outcome', 'approved');

    $this->getJson(API.'/workflows/licence_application/versions')
        ->assertOk()
        ->assertJsonPath('data.0.number', 1)
        ->assertJsonPath('data.0.status', 'published');

    $this->getJson(API.'/workflows')
        ->assertOk()
        ->assertJsonPath('data.0.name', 'Licence application')
        ->assertJsonPath('meta.next_cursor', null);
});

it('returns empty configuration as a JSON object', function (): void {
    allowWorkflowAbilities('workflow.view', 'workflow.edit');
    $this->actingAs($this->user);
    $this->postJson(API.'/workflows', ['key' => 'licence_application', 'name' => 'Licence application']);
    $draft = $this->postJson(API.'/workflows/licence_application/versions')->json('data');

    $content = $this->putJson(API."/versions/{$draft['id']}/graph", ['revision' => 0, ...designerGraph()])
        ->assertOk()
        ->getContent();

    expect($content)->toContain('"type":"core.start","configuration":{}');
});

it('requires authentication', function (): void {
    $this->getJson(API.'/workflows')
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'unauthenticated');
});

it('denies every action whose gate the host has not defined', function (string $method, string $uri): void {
    $this->actingAs($this->user);

    $this->json($method, API.$uri, ['key' => 'licence_application', 'name' => 'Licence application'])
        ->assertForbidden()
        ->assertJsonPath('code', 'forbidden')
        ->assertJsonPath('status', 403);
})->with([
    'list workflows' => ['GET', '/workflows'],
    'create a workflow' => ['POST', '/workflows'],
    'create a draft' => ['POST', '/workflows/licence_application/versions'],
    'publish' => ['POST', '/versions/01933b5e-7b00-7000-8000-000000000001/publish'],
]);

it('checks the publish gate separately from the edit gate', function (): void {
    allowWorkflowAbilities('workflow.view', 'workflow.edit');
    $this->actingAs($this->user);
    $this->postJson(API.'/workflows', ['key' => 'licence_application', 'name' => 'Licence application']);
    $draft = $this->postJson(API.'/workflows/licence_application/versions')->json('data');

    $this->postJson(API."/versions/{$draft['id']}/publish")->assertForbidden();
});

it('returns problem details with a stable code and the caller correlation id', function (): void {
    allowWorkflowAbilities('workflow.edit');
    $this->actingAs($this->user);
    $this->postJson(API.'/workflows', ['key' => 'licence_application', 'name' => 'Licence application']);

    $this->postJson(API.'/workflows', ['key' => 'licence_application', 'name' => 'Again'], ['X-Request-Id' => 'req-123'])
        ->assertConflict()
        ->assertHeader('X-Request-Id', 'req-123')
        ->assertExactJson([
            'type' => 'about:blank',
            'title' => 'Conflict',
            'status' => 409,
            'detail' => 'A workflow with the key [licence_application] already exists.',
            'code' => 'workflow_key_taken',
            'correlation_id' => 'req-123',
        ]);
});

it('generates a correlation id when the caller sends none or an unsafe one', function (): void {
    allowWorkflowAbilities('workflow.view');
    $this->actingAs($this->user);

    $response = $this->getJson(API.'/workflows', ['X-Request-Id' => 'bad id<script>'])->assertOk();

    expect($response->headers->get('X-Request-Id'))->toMatch('/\A[0-9a-f-]{36}\z/');
});

it('maps workflow errors to their status and code', function (Closure $request, int $status, string $code): void {
    allowWorkflowAbilities('workflow.view', 'workflow.edit', 'workflow.publish');
    $this->actingAs($this->user);
    $this->postJson(API.'/workflows', ['key' => 'licence_application', 'name' => 'Licence application']);
    $draft = $this->postJson(API.'/workflows/licence_application/versions')->json('data');

    $request($this, $draft['id'])
        ->assertStatus($status)
        ->assertJsonPath('code', $code);
})->with([
    'unknown workflow' => [fn ($test) => $test->getJson(API.'/workflows/unknown/versions'), 404, 'workflow_not_found'],
    'malformed version id' => [fn ($test) => $test->getJson(API.'/versions/not-a-uuid'), 404, 'workflow_version_not_found'],
    'second draft' => [fn ($test) => $test->postJson(API.'/workflows/licence_application/versions'), 409, 'draft_already_exists'],
    'stale revision' => [fn ($test, $id) => $test->putJson(API."/versions/{$id}/graph", ['revision' => 5, ...designerGraph()]), 409, 'workflow_version_conflict'],
    'invalid graph' => [fn ($test, $id) => $test->postJson(API."/versions/{$id}/publish"), 422, 'invalid_workflow_graph'],
    'missing revision' => [fn ($test, $id) => $test->putJson(API."/versions/{$id}/graph", designerGraph()), 422, 'validation_failed'],
    'invalid key' => [fn ($test) => $test->postJson(API.'/workflows', ['key' => 'Bad Key', 'name' => 'x']), 422, 'validation_failed'],
    'unknown cursor' => [fn ($test) => $test->getJson(API.'/workflows?after=01933b5e-7b00-7000-8000-000000000001'), 422, 'validation_failed'],
]);

it('lists validation errors by field', function (): void {
    allowWorkflowAbilities('workflow.edit');
    $this->actingAs($this->user);

    $this->postJson(API.'/workflows', ['name' => ''])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['key', 'name']);
});

it('pages through workflows with a cursor', function (): void {
    allowWorkflowAbilities('workflow.view', 'workflow.edit');
    $this->actingAs($this->user);

    foreach (['first', 'second', 'third'] as $key) {
        $this->postJson(API.'/workflows', ['key' => $key, 'name' => ucfirst($key)]);
    }

    $page = $this->getJson(API.'/workflows?limit=2')->assertJsonCount(2, 'data');
    $next = $this->getJson(API.'/workflows?limit=2&after='.$page->json('meta.next_cursor'));

    $next->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.key', 'third')
        ->assertJsonPath('meta.next_cursor', null);
});

it('registers no routes when the API is disabled', function (): void {
    Route::setRoutes(new RouteCollection);
    config(['laravel-workflow.routes.enabled' => false]);

    (new LaravelWorkflowServiceProvider($this->app))->boot();

    $names = array_keys(Route::getRoutes()->getRoutesByName());

    expect(array_filter($names, fn (string $name): bool => str_starts_with($name, 'laravel-workflow.')))->toBe([]);
});
