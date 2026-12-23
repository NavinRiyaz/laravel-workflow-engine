<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use NavinPrakash\LaravelWorkflow\Application\DTOs\WorkflowSubject;
use NavinPrakash\LaravelWorkflow\Application\UseCases\CreateDraftVersion;
use NavinPrakash\LaravelWorkflow\Application\UseCases\CreateWorkflowDefinition;
use NavinPrakash\LaravelWorkflow\Application\UseCases\PublishWorkflowVersion;

const RUNTIME_ABILITIES = ['workflow.start', 'workflow.inspect', 'workflow.decide', 'workflow.resubmit', 'workflow.cancel'];

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    // designerGraph() assigns its human task to user 42.
    publishFirstVersion('licence_application');
});

function actingAsUser(object $test, int $id): void
{
    $user = new User;
    $user->forceFill(['id' => $id]);
    $test->actingAs($user);
}

/**
 * Start licence_application for application 1001 and return its ID.
 */
function startApplication(object $test): string
{
    return $test->postJson(API.'/workflows/licence_application/instances', [
        'subject_type' => 'application',
        'subject_id' => '1001',
        'context' => ['cost' => 7_500_000],
    ])->assertCreated()->json('data.id');
}

it('starts a workflow, lists the task and completes it', function (): void {
    allowWorkflowAbilities(...RUNTIME_ABILITIES);
    actingAsUser($this, 42);

    $started = $this->postJson(API.'/workflows/licence_application/instances', [
        'subject_type' => 'application',
        'subject_id' => '1001',
    ])->assertCreated()
        ->assertJsonPath('data.workflow_key', 'licence_application')
        ->assertJsonPath('data.version_number', 1)
        ->assertJsonPath('data.status', 'waiting')
        ->assertJsonPath('data.waiting_tasks.0.title', 'Clerk review')
        ->assertJsonPath('data.waiting_tasks.0.outcomes', ['approved', 'rejected'])
        ->assertJsonPath('data.waiting_tasks.0.assignees', ['42'])
        ->assertJsonPath('data.waiting_tasks.0.assigned_to_me', true)
        ->assertJsonPath('data.waiting_tasks.0.approvals', null)
        ->json('data');

    $this->getJson(API.'/tasks')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.instance_id', $started['id'])
        ->assertJsonPath('data.0.subject_id', '1001')
        ->assertJsonPath('data.0.title', 'Clerk review')
        ->assertJsonPath('data.0.outcomes', ['approved', 'rejected']);

    $this->getJson(API.'/instances?subject_type=application&subject_id=1001')
        ->assertOk()
        ->assertJsonPath('data.0.id', $started['id']);

    $this->postJson(API."/instances/{$started['id']}/complete", ['outcome' => 'approved'])
        ->assertOk()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.waiting_tasks', []);

    $this->getJson(API.'/tasks')->assertJsonCount(0, 'data');

    $history = $this->getJson(API."/instances/{$started['id']}/history")->assertOk()->json('data');

    expect(array_column($history, 'type'))->toBe([
        'workflow.started',
        'transition.followed',
        'human_task.waiting',
        'human_task.assigned',
        'human_task.completed',
        'transition.followed',
        'workflow.completed',
    ])->and($history[4]['actor'])->toBe('42')
        ->and($history[4]['data']['outcome'])->toBe('approved');
});

it('tells a user who is not assigned that the task is not theirs', function (): void {
    allowWorkflowAbilities(...RUNTIME_ABILITIES);
    actingAsUser($this, 42);
    $instanceId = startApplication($this);

    actingAsUser($this, 7);

    $this->getJson(API."/instances/{$instanceId}")
        ->assertOk()
        ->assertJsonPath('data.waiting_tasks.0.assignees', ['42'])
        ->assertJsonPath('data.waiting_tasks.0.assigned_to_me', false);
});

it('returns a task for clarification and resubmits it to the same officer', function (): void {
    allowWorkflowAbilities(...RUNTIME_ABILITIES);
    actingAsUser($this, 42);
    $instanceId = startApplication($this);

    $this->postJson(API."/instances/{$instanceId}/return", ['reason' => 'Attach the site plan.'])
        ->assertOk()
        ->assertJsonPath('data.status', 'returned')
        ->assertJsonPath('data.waiting_tasks', []);

    $this->postJson(API."/instances/{$instanceId}/resubmit")
        ->assertOk()
        ->assertJsonPath('data.status', 'waiting')
        ->assertJsonPath('data.waiting_tasks.0.assignees', ['42']);
});

it('cancels a workflow once and refuses to cancel a finished one', function (): void {
    allowWorkflowAbilities(...RUNTIME_ABILITIES);
    actingAsUser($this, 42);
    $cancelled = startApplication($this);
    $completed = startApplication($this);
    $this->postJson(API."/instances/{$completed}/complete", ['outcome' => 'rejected'])->assertOk();

    $this->postJson(API."/instances/{$cancelled}/cancel", ['reason' => 'Withdrawn by the applicant.'])
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    $this->postJson(API."/instances/{$cancelled}/cancel", ['reason' => 'Again.'])
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    $this->postJson(API."/instances/{$completed}/cancel", ['reason' => 'Too late.'])
        ->assertConflict()
        ->assertJsonPath('code', 'workflow_finished');
});

it('gives gates the business record and the workflow key', function (): void {
    allowWorkflowAbilities('workflow.inspect');
    Gate::define('workflow.start', fn ($user, WorkflowSubject $subject, string $key): bool => $subject->type === 'application' && $subject->id === '1001' && $key === 'licence_application');
    actingAsUser($this, 42);

    startApplication($this);

    $this->postJson(API.'/workflows/licence_application/instances', ['subject_type' => 'application', 'subject_id' => '2002'])
        ->assertForbidden()
        ->assertJsonPath('code', 'forbidden');
});

it('denies every runtime action whose gate the host has not defined', function (string $ability, Closure $request): void {
    allowWorkflowAbilities(...array_diff(RUNTIME_ABILITIES, [$ability]));
    actingAsUser($this, 42);
    $instanceId = startApplication($this);

    $request($this, $instanceId)
        ->assertForbidden()
        ->assertJsonPath('code', 'forbidden');
})->with([
    'inspect' => ['workflow.inspect', fn ($test, $id) => $test->getJson(API."/instances/{$id}")],
    'history' => ['workflow.inspect', fn ($test, $id) => $test->getJson(API."/instances/{$id}/history")],
    'decide' => ['workflow.decide', fn ($test, $id) => $test->postJson(API."/instances/{$id}/complete", ['outcome' => 'approved'])],
    'return' => ['workflow.decide', fn ($test, $id) => $test->postJson(API."/instances/{$id}/return", ['reason' => 'x'])],
    'resubmit' => ['workflow.resubmit', fn ($test, $id) => $test->postJson(API."/instances/{$id}/resubmit")],
    'cancel' => ['workflow.cancel', fn ($test, $id) => $test->postJson(API."/instances/{$id}/cancel", ['reason' => 'x'])],
]);

it('denies starting a workflow without the start gate', function (): void {
    allowWorkflowAbilities('workflow.inspect');
    actingAsUser($this, 42);

    $this->postJson(API.'/workflows/licence_application/instances', ['subject_type' => 'application', 'subject_id' => '1001'])
        ->assertForbidden();
});

it('refuses a decision from a user who is not assigned to the task', function (): void {
    allowWorkflowAbilities(...RUNTIME_ABILITIES);
    actingAsUser($this, 42);
    $instanceId = startApplication($this);
    actingAsUser($this, 7);

    $this->getJson(API.'/tasks')->assertJsonCount(0, 'data');

    $this->postJson(API."/instances/{$instanceId}/complete", ['outcome' => 'approved'])
        ->assertForbidden()
        ->assertJsonPath('code', 'not_assigned');
});

it('maps runtime errors to their status and code', function (Closure $request, int $status, string $code): void {
    allowWorkflowAbilities(...RUNTIME_ABILITIES);
    actingAsUser($this, 42);
    app(CreateWorkflowDefinition::class)->execute('unpublished', 'Unpublished');
    $instanceId = startApplication($this);

    $request($this, $instanceId)
        ->assertStatus($status)
        ->assertJsonPath('code', $code);
})->with([
    'unknown instance' => [fn ($test) => $test->getJson(API.'/instances/01933b5e-7b00-7000-8000-000000000001'), 404, 'workflow_instance_not_found'],
    'malformed instance id' => [fn ($test) => $test->getJson(API.'/instances/42'), 404, 'workflow_instance_not_found'],
    'unknown workflow' => [fn ($test) => $test->postJson(API.'/workflows/unknown/instances', ['subject_type' => 'a', 'subject_id' => '1']), 404, 'workflow_not_found'],
    'no published version' => [fn ($test) => $test->postJson(API.'/workflows/unpublished/instances', ['subject_type' => 'a', 'subject_id' => '1']), 409, 'no_published_version'],
    'resubmit while waiting' => [fn ($test, $id) => $test->postJson(API."/instances/{$id}/resubmit"), 409, 'workflow_not_returned'],
    'invalid outcome' => [fn ($test, $id) => $test->postJson(API."/instances/{$id}/complete", ['outcome' => 'maybe']), 422, 'invalid_outcome'],
    'missing outcome' => [fn ($test, $id) => $test->postJson(API."/instances/{$id}/complete"), 422, 'validation_failed'],
    'missing subject' => [fn ($test) => $test->getJson(API.'/instances'), 422, 'validation_failed'],
]);

it('refuses to complete a task that is no longer waiting', function (): void {
    allowWorkflowAbilities(...RUNTIME_ABILITIES);
    actingAsUser($this, 42);
    $instanceId = startApplication($this);
    $this->postJson(API."/instances/{$instanceId}/return", ['reason' => 'Attach the site plan.']);

    $this->postJson(API."/instances/{$instanceId}/complete", ['outcome' => 'approved'])
        ->assertConflict()
        ->assertJsonPath('code', 'task_not_waiting');
});

it('requires authentication for the task inbox', function (): void {
    $this->getJson(API.'/tasks')
        ->assertUnauthorized()
        ->assertJsonPath('code', 'unauthenticated');
});

it('starts the latest published version and never a draft', function (): void {
    allowWorkflowAbilities(...RUNTIME_ABILITIES);
    actingAsUser($this, 42);
    $draft = app(CreateDraftVersion::class)->execute('licence_application');

    $this->postJson(API.'/workflows/licence_application/instances', ['subject_type' => 'application', 'subject_id' => '1001'])
        ->assertJsonPath('data.version_number', 1);

    app(PublishWorkflowVersion::class)->execute($draft->id());

    $this->postJson(API.'/workflows/licence_application/instances', ['subject_type' => 'application', 'subject_id' => '1002'])
        ->assertJsonPath('data.version_number', 2);
});

it('delegates a task and takes it back', function (): void {
    allowWorkflowAbilities(...RUNTIME_ABILITIES);
    Gate::define('workflow.delegate', fn ($user, WorkflowSubject $subject, string $delegate): bool => $delegate === '7');
    actingAsUser($this, 42);
    $instanceId = startApplication($this);

    $this->postJson(API."/instances/{$instanceId}/delegate", ['to' => '9', 'reason' => 'On leave'])->assertForbidden();

    $this->postJson(API."/instances/{$instanceId}/delegate", ['to' => '7', 'reason' => 'On leave'])
        ->assertOk()
        ->assertJsonPath('data.waiting_tasks.0.assignees', ['7'])
        ->assertJsonPath('data.waiting_tasks.0.assigned_to_me', false)
        ->assertJsonPath('data.waiting_tasks.0.delegated_by_me', true);

    actingAsUser($this, 7);

    $this->getJson(API.'/tasks')->assertJsonPath('data.0.on_behalf_of', '42');
    $this->getJson(API."/instances/{$instanceId}")
        ->assertJsonPath('data.waiting_tasks.0.assigned_to_me', true)
        ->assertJsonPath('data.waiting_tasks.0.on_behalf_of', '42')
        ->assertJsonPath('data.waiting_tasks.0.delegated_by_me', false);

    actingAsUser($this, 42);

    $this->postJson(API."/instances/{$instanceId}/take-back")
        ->assertOk()
        ->assertJsonPath('data.waiting_tasks.0.assignees', ['42'])
        ->assertJsonPath('data.waiting_tasks.0.delegated_by_me', false);

    $this->postJson(API."/instances/{$instanceId}/take-back")
        ->assertConflict()
        ->assertJsonPath('code', 'assignment_conflict');
});

it('lets an administrator reassign a task and add an assignee', function (): void {
    allowWorkflowAbilities(...RUNTIME_ABILITIES);
    actingAsUser($this, 42);
    $instanceId = startApplication($this);
    actingAsUser($this, 1);

    $this->postJson(API."/instances/{$instanceId}/reassign", ['from' => '42', 'to' => '7', 'reason' => 'On leave'])
        ->assertForbidden();

    allowWorkflowAbilities('workflow.reassign');

    $this->postJson(API."/instances/{$instanceId}/reassign", ['from' => '42', 'to' => '7', 'reason' => 'On leave'])
        ->assertOk()
        ->assertJsonPath('data.waiting_tasks.0.assignees', ['7']);

    $this->postJson(API."/instances/{$instanceId}/assignees", ['assignee' => '9', 'reason' => 'Second reviewer'])
        ->assertOk()
        ->assertJsonPath('data.waiting_tasks.0.assignees', ['7', '9']);

    $this->postJson(API."/instances/{$instanceId}/reassign", ['from' => '42', 'to' => '5', 'reason' => 'Again'])
        ->assertConflict()
        ->assertJsonPath('code', 'assignment_conflict');

    $this->postJson(API."/instances/{$instanceId}/assignees", ['reason' => 'No one'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'validation_failed');

    $history = $this->getJson(API."/instances/{$instanceId}/history")->json('data');

    expect(array_column($history, 'type'))->toContain('human_task.reassigned', 'human_task.assignee_added');
});

it('records the logged-in user as the one who started the workflow', function (): void {
    allowWorkflowAbilities(...RUNTIME_ABILITIES);
    actingAsUser($this, 42);
    $instanceId = startApplication($this);

    $history = $this->getJson(API."/instances/{$instanceId}/history")->json('data');

    expect($history[0]['type'])->toBe('workflow.started')
        ->and($history[0]['actor'])->toBe('42');
});
