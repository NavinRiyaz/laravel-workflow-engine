<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowInstanceReader;
use NavinPrakash\LaravelWorkflow\Application\DTOs\OpenTask;
use NavinPrakash\LaravelWorkflow\Application\DTOs\WorkflowSubject;
use NavinPrakash\LaravelWorkflow\Application\UseCases\StartWorkflow;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowInstanceStatus;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    // designerGraph() assigns its "Clerk review" task to user 42.
    publishFirstVersion('licence_application');
    $this->instanceId = app(StartWorkflow::class)->execute('licence_application', 'application', '1001')->instance()->id()->toString();
});

function bladeUser(object $test, int $id): void
{
    $test->actingAs((new User)->forceFill(['id' => $id]));
}

function bladeStatus(string $instanceId): WorkflowInstanceStatus
{
    return app(WorkflowInstanceReader::class)->find(PublicId::fromString($instanceId))->status();
}

function bladeTaskId(string $instanceId): string
{
    return app(WorkflowInstanceReader::class)->find(PublicId::fromString($instanceId))->waitingTasks()[0]->nodeId->toString();
}

it('lists the logged-in user\'s tasks with links to their screens', function (): void {
    bladeUser($this, 42);

    $this->blade('<x-workflow::task-inbox :link="$link" />', ['link' => fn (OpenTask $task): string => '/tasks/'.$task->workflowInstanceId()->toString()])
        ->assertSee('Clerk review')
        ->assertSee('application 1001')
        ->assertSee('href="/tasks/'.$this->instanceId.'"', false);
});

it('tells a user without tasks that nothing is waiting', function (): void {
    bladeUser($this, 7);

    $this->blade('<x-workflow::task-inbox />')
        ->assertSee('No tasks are waiting for you.')
        ->assertDontSee('Clerk review');
});

it('shows the workflow with decision buttons to its assignee', function (): void {
    allowWorkflowAbilities('workflow.inspect');
    bladeUser($this, 42);

    $this->blade('<x-workflow::instance :id="$id" :actor-label="$actor" />', [
        'id' => $this->instanceId,
        'actor' => fn (string $id): string => "Officer {$id}",
    ])
        ->assertSee('Clerk review')
        ->assertSee('waiting')
        ->assertSee('<button type="submit" name="outcome" value="approved">Approved</button>', false)
        ->assertSee('Return for clarification')
        ->assertSee('Task assigned to Officer 42')
        ->assertDontSee('Cancel workflow');
});

it('shows other users that the task waits for someone else', function (): void {
    allowWorkflowAbilities('workflow.inspect');
    bladeUser($this, 7);

    $this->blade('<x-workflow::instance :id="$id" :allow-cancel="true" />', ['id' => $this->instanceId])
        ->assertSee('This task is waiting for someone else.')
        ->assertDontSee('name="outcome"', false)
        ->assertSee('Cancel workflow');
});

it('shows nothing of a workflow the user may not inspect or that does not exist', function (string $id, string $message): void {
    Gate::define('workflow.inspect', fn ($user, WorkflowSubject $subject): bool => $subject->id !== '1001');
    bladeUser($this, 42);

    $this->blade('<x-workflow::instance :id="$id" />', ['id' => $id === 'instance' ? $this->instanceId : $id])
        ->assertSee($message)
        ->assertDontSee('Clerk review');
})->with([
    'denied' => ['instance', 'You are not allowed to see this workflow.'],
    'unknown' => ['019a0000-0000-7000-8000-000000000001', 'This workflow was not found.'],
    'malformed' => ['not-an-id', 'This workflow was not found.'],
]);

it('records a decision from the form and redirects back with a message', function (): void {
    allowWorkflowAbilities('workflow.decide', 'workflow.inspect');
    bladeUser($this, 42);

    $this->from('/applications/1001')
        ->post("/workflow/instances/{$this->instanceId}/complete", ['outcome' => 'approved', 'node_id' => bladeTaskId($this->instanceId)])
        ->assertRedirect('/applications/1001')
        ->assertSessionHas('workflow.status', 'Your decision was recorded.');

    expect(bladeStatus($this->instanceId))->toBe(WorkflowInstanceStatus::Completed);

    $this->blade('<x-workflow::instance :id="$id" />', ['id' => $this->instanceId])
        ->assertSee('Your decision was recorded.')
        ->assertSee('completed');
});

it('returns, resubmits and cancels from the forms', function (): void {
    allowWorkflowAbilities('workflow.decide', 'workflow.resubmit', 'workflow.cancel');
    bladeUser($this, 42);

    $this->post("/workflow/instances/{$this->instanceId}/return", ['reason' => 'Attach the site plan.', 'node_id' => bladeTaskId($this->instanceId)])
        ->assertSessionHas('workflow.status', 'The workflow was returned for clarification.');
    expect(bladeStatus($this->instanceId))->toBe(WorkflowInstanceStatus::Returned);

    $this->post("/workflow/instances/{$this->instanceId}/resubmit")
        ->assertSessionHas('workflow.status', 'The workflow was resubmitted.');
    expect(bladeStatus($this->instanceId))->toBe(WorkflowInstanceStatus::Waiting);

    $this->post("/workflow/instances/{$this->instanceId}/cancel", ['reason' => 'Withdrawn.'])
        ->assertSessionHas('workflow.status', 'The workflow was cancelled.');
    expect(bladeStatus($this->instanceId))->toBe(WorkflowInstanceStatus::Cancelled);
});

it('shows the engine\'s refusal on the screen instead of an error page', function (): void {
    allowWorkflowAbilities('workflow.decide');
    bladeUser($this, 7);

    $this->post("/workflow/instances/{$this->instanceId}/complete", ['outcome' => 'approved', 'node_id' => bladeTaskId($this->instanceId)])
        ->assertRedirect()
        ->assertSessionHas('workflow.instance', $this->instanceId)
        ->assertSessionHas('workflow.error');

    expect(bladeStatus($this->instanceId))->toBe(WorkflowInstanceStatus::Waiting);
});

it('refuses a form when the gate denies it', function (): void {
    bladeUser($this, 42);

    $this->post("/workflow/instances/{$this->instanceId}/complete", ['outcome' => 'approved', 'node_id' => bladeTaskId($this->instanceId)])
        ->assertForbidden();

    expect(bladeStatus($this->instanceId))->toBe(WorkflowInstanceStatus::Waiting);
});

it('requires a login, a reason and a task for the forms', function (): void {
    allowWorkflowAbilities('workflow.decide');
    Route::get('login', fn (): string => 'Log in')->name('login');

    $this->post("/workflow/instances/{$this->instanceId}/return", ['reason' => 'x', 'node_id' => bladeTaskId($this->instanceId)])
        ->assertRedirect('/login');
    expect(bladeStatus($this->instanceId))->toBe(WorkflowInstanceStatus::Waiting);

    bladeUser($this, 42);

    $this->post("/workflow/instances/{$this->instanceId}/return", ['node_id' => bladeTaskId($this->instanceId)])
        ->assertSessionHasErrors('reason');
    $this->post("/workflow/instances/{$this->instanceId}/complete", ['outcome' => 'approved'])
        ->assertSessionHasErrors('node_id');
});

it('registers the form routes when the web config enables them', function (): void {
    expect(app('router')->has('laravel-workflow-web.instances.complete'))->toBeTrue();
});
