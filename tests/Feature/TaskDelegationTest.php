<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowInstanceReader;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\HumanTaskNotWaiting;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\NotAssignedToTask;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\TaskAssignmentConflict;
use NavinPrakash\LaravelWorkflow\Application\Services\WorkflowExecutionService;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowInstanceStatus;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowHistoryModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowInstanceModel;

// startCommitteeTask(), committeeVotes() and currentNodeOf() live in tests/Pest.php.

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);
    $this->service = app(WorkflowExecutionService::class);
});

/**
 * @return array<string, mixed>
 */
function lastEventData(PublicId $instanceId, string $type): array
{
    $instance = WorkflowInstanceModel::query()->where('public_id', $instanceId->toString())->sole();
    $data = WorkflowHistoryModel::query()
        ->where('workflow_instance_id', $instance->id)
        ->where('event_type', $type)
        ->orderByDesc('id')
        ->value('data');

    return is_string($data) ? json_decode($data, true) : (array) $data;
}

it('moves a seat to another person, who then decides as themselves', function (): void {
    $task = startCommitteeTask(['strategy' => 'any'], ['clerk:1', 'clerk:2']);

    $this->service->reassignTask($task['instanceId'], 'clerk:1', 'clerk:3', 'admin:1', 'On leave');

    expect(committeeVotes($task['instanceId']))->toEqual([
        'clerk:1' => ['reassigned', null],
        'clerk:2' => ['active', null],
        'clerk:3' => ['active', null],
    ])
        ->and(lastEventData($task['instanceId'], 'human_task.reassigned'))->toEqual(['from' => 'clerk:1', 'to' => 'clerk:3', 'reason' => 'On leave'])
        ->and(fn () => $this->service->completeHumanTask($task['instanceId'], 'approved', 'clerk:1'))->toThrow(NotAssignedToTask::class);

    $state = $this->service->completeHumanTask($task['instanceId'], 'approved', 'clerk:3');

    expect($state->instance()->status())->toBe(WorkflowInstanceStatus::Completed)
        ->and(lastEventData($task['instanceId'], 'human_task.completed'))->toEqual(['outcome' => 'approved']);
});

it('lets a delegate vote on behalf of the assignee without adding a vote', function (): void {
    $task = startCommitteeTask(['strategy' => 'all', 'outcome' => 'approved'], ['clerk:1', 'clerk:2']);

    $this->service->delegateTask($task['instanceId'], 'clerk:1', 'deputy:1', 'Conflict of schedule');
    $this->service->completeHumanTask($task['instanceId'], 'approved', 'deputy:1');

    expect(lastEventData($task['instanceId'], 'human_task.delegated'))->toEqual(['from' => 'clerk:1', 'to' => 'deputy:1', 'reason' => 'Conflict of schedule'])
        ->and(lastEventData($task['instanceId'], 'human_task.voted'))->toEqual(['outcome' => 'approved', 'on_behalf_of' => 'clerk:1'])
        ->and(currentNodeOf($task['instanceId']))->not->toBe($task['approvedEnd']->toString());

    // Two seats, two approvals: the delegation did not add a third seat.
    $state = $this->service->completeHumanTask($task['instanceId'], 'approved', 'clerk:2');

    expect($state->instance()->status())->toBe(WorkflowInstanceStatus::Completed)
        ->and(currentNodeOf($task['instanceId']))->toBe($task['approvedEnd']->toString());
});

it('refuses moves that would give someone a second vote', function (Closure $move, string $message): void {
    $task = startCommitteeTask(['strategy' => 'all', 'outcome' => 'approved'], ['clerk:1', 'clerk:2']);
    $this->service->completeHumanTask($task['instanceId'], 'approved', 'clerk:2');

    expect(fn () => $move($this->service, $task['instanceId']))
        ->toThrow(TaskAssignmentConflict::class, $message);
})->with([
    'delegate to another assignee' => [
        fn ($service, $id) => $service->delegateTask($id, 'clerk:1', 'clerk:2', 'Busy'),
        '"clerk:2" has already decided this task.',
    ],
    'reassign to someone who voted' => [
        fn ($service, $id) => $service->reassignTask($id, 'clerk:1', 'clerk:2', 'admin:1', 'Busy'),
        '"clerk:2" has already decided this task.',
    ],
    'reassign from someone who voted' => [
        fn ($service, $id) => $service->reassignTask($id, 'clerk:2', 'clerk:3', 'admin:1', 'Busy'),
        '"clerk:2" has no active assignment on this task.',
    ],
    'add an active assignee' => [
        fn ($service, $id) => $service->addAssignee($id, 'clerk:1', 'admin:1', 'Busy'),
        '"clerk:1" is already assigned to this task.',
    ],
    'delegate again' => [
        function ($service, $id) {
            $service->delegateTask($id, 'clerk:1', 'deputy:1', 'Busy');
            $service->delegateTask($id, 'deputy:1', 'deputy:2', 'Busy too');
        },
        'A delegate cannot delegate the task again.',
    ],
]);

it('refuses to delegate a seat that already voted', function (): void {
    $task = startCommitteeTask(['strategy' => 'all', 'outcome' => 'approved'], ['clerk:1', 'clerk:2']);
    $this->service->completeHumanTask($task['instanceId'], 'approved', 'clerk:1');

    expect(fn () => $this->service->delegateTask($task['instanceId'], 'clerk:1', 'deputy:1', 'Busy'))
        ->toThrow(NotAssignedToTask::class);
});

it('takes a delegation back while the delegate has not decided', function (): void {
    $task = startCommitteeTask(['strategy' => 'any'], ['clerk:1']);
    $this->service->delegateTask($task['instanceId'], 'clerk:1', 'deputy:1', 'Busy');

    $this->service->revokeDelegation($task['instanceId'], 'clerk:1');

    expect(committeeVotes($task['instanceId']))->toEqual([
        'clerk:1' => ['active', null],
        'deputy:1' => ['cancelled', null],
    ])
        ->and(lastEventData($task['instanceId'], 'human_task.delegation_revoked'))->toEqual(['from' => 'deputy:1', 'to' => 'clerk:1'])
        ->and(fn () => $this->service->completeHumanTask($task['instanceId'], 'approved', 'deputy:1'))->toThrow(NotAssignedToTask::class)
        ->and(fn () => $this->service->revokeDelegation($task['instanceId'], 'clerk:1'))
        ->toThrow(TaskAssignmentConflict::class, '"clerk:1" has no delegation on this task to take back.');

    // The same delegate can be chosen again: the earlier assignment is reopened.
    $this->service->delegateTask($task['instanceId'], 'clerk:1', 'deputy:1', 'Busy again');

    expect(committeeVotes($task['instanceId']))->toEqual([
        'clerk:1' => ['delegated', null],
        'deputy:1' => ['active', null],
    ]);
});

it('cannot take back a delegation once the delegate voted', function (): void {
    $task = startCommitteeTask(['strategy' => 'all', 'outcome' => 'approved'], ['clerk:1', 'clerk:2']);
    $this->service->delegateTask($task['instanceId'], 'clerk:1', 'deputy:1', 'Busy');
    $this->service->completeHumanTask($task['instanceId'], 'approved', 'deputy:1');

    expect(fn () => $this->service->revokeDelegation($task['instanceId'], 'clerk:1'))
        ->toThrow(TaskAssignmentConflict::class);
});

it('reopens the earlier assignment when a task moves back to its assignee', function (): void {
    $task = startCommitteeTask(['strategy' => 'any'], ['clerk:1']);

    $this->service->reassignTask($task['instanceId'], 'clerk:1', 'clerk:2', 'admin:1', 'On leave');
    $this->service->reassignTask($task['instanceId'], 'clerk:2', 'clerk:1', 'admin:1', 'Back from leave');

    expect(committeeVotes($task['instanceId']))->toEqual([
        'clerk:1' => ['active', null],
        'clerk:2' => ['reassigned', null],
    ]);
});

it('adds an assignee so an unreachable threshold can be met', function (): void {
    $task = startCommitteeTask(['strategy' => 'threshold', 'outcome' => 'approved', 'count' => 3], ['clerk:1', 'clerk:2']);
    $this->service->completeHumanTask($task['instanceId'], 'approved', 'clerk:1');
    $this->service->completeHumanTask($task['instanceId'], 'approved', 'clerk:2');

    $this->service->addAssignee($task['instanceId'], 'clerk:3', 'admin:1', 'Committee needs a third member');
    $state = $this->service->completeHumanTask($task['instanceId'], 'approved', 'clerk:3');

    expect(lastEventData($task['instanceId'], 'human_task.assignee_added'))->toEqual(['assignee' => 'clerk:3', 'reason' => 'Committee needs a third member'])
        ->and($state->instance()->status())->toBe(WorkflowInstanceStatus::Completed)
        ->and(currentNodeOf($task['instanceId']))->toBe($task['approvedEnd']->toString());
});

it('reports delegates and counts approvals by seat', function (): void {
    $task = startCommitteeTask(['strategy' => 'all', 'outcome' => 'approved'], ['clerk:1', 'clerk:2']);
    $this->service->delegateTask($task['instanceId'], 'clerk:1', 'deputy:1', 'Busy');

    $view = app(WorkflowInstanceReader::class)->find($task['instanceId']);

    expect($view->assignees())->toBe(['clerk:2', 'deputy:1'])
        ->and($view->onBehalfOf())->toBe(['deputy:1' => 'clerk:1'])
        ->and($view->approvals())->toBe(['required' => 2, 'received' => 0]);
});

it('refuses moves on a task that is not waiting', function (): void {
    $task = startCommitteeTask(['strategy' => 'any'], ['clerk:1']);
    $this->service->completeHumanTask($task['instanceId'], 'approved', 'clerk:1');

    expect(fn () => $this->service->addAssignee($task['instanceId'], 'clerk:2', 'admin:1', 'Late'))
        ->toThrow(HumanTaskNotWaiting::class);
});
