<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowInstanceReader;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\NotAssignedToTask;
use NavinPrakash\LaravelWorkflow\Application\Services\WorkflowExecutionService;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowInstanceStatus;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowHistoryModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowInstanceModel;

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);
});

// startCommitteeTask(), committeeVotes(), committeeEventTypes() and currentNodeOf() live in tests/Pest.php.

it('waits for every assignee to approve with the all strategy', function (): void {
    $task = startCommitteeTask(['strategy' => 'all', 'outcome' => 'approved'], ['1', '2']);
    $service = app(WorkflowExecutionService::class);

    $state = $service->completeHumanTask($task['instanceId'], 'approved', '1');

    expect($state->instance()->status())->toBe(WorkflowInstanceStatus::Waiting)
        ->and(committeeVotes($task['instanceId']))->toBe(['1' => ['completed', 'approved'], '2' => ['active', null]])
        ->and(committeeEventTypes($task['instanceId']))->toContain('human_task.voted')
        ->and(committeeEventTypes($task['instanceId']))->not->toContain('human_task.completed');

    $state = $service->completeHumanTask($task['instanceId'], 'approved', '2');

    expect($state->instance()->status())->toBe(WorkflowInstanceStatus::Completed)
        ->and(currentNodeOf($task['instanceId']))->toBe($task['approvedEnd']->toString())
        ->and(committeeVotes($task['instanceId']))->toBe(['1' => ['completed', 'approved'], '2' => ['completed', 'approved']]);
});

it('decides with the threshold strategy once enough assignees approve', function (): void {
    $task = startCommitteeTask(['strategy' => 'threshold', 'outcome' => 'approved', 'count' => 2], ['1', '2', '3']);
    $service = app(WorkflowExecutionService::class);

    $service->completeHumanTask($task['instanceId'], 'approved', '3');
    $state = $service->completeHumanTask($task['instanceId'], 'approved', '1');

    expect($state->instance()->status())->toBe(WorkflowInstanceStatus::Completed)
        ->and(currentNodeOf($task['instanceId']))->toBe($task['approvedEnd']->toString())
        ->and(committeeVotes($task['instanceId']))->toBe([
            '1' => ['completed', 'approved'],
            '2' => ['cancelled', null],
            '3' => ['completed', 'approved'],
        ]);
});

it('lets one assignee decide any outcome other than the approval', function (): void {
    $task = startCommitteeTask(['strategy' => 'all', 'outcome' => 'approved'], ['1', '2', '3']);
    $service = app(WorkflowExecutionService::class);

    $service->completeHumanTask($task['instanceId'], 'approved', '1');
    $state = $service->completeHumanTask($task['instanceId'], 'rejected', '2');

    expect($state->instance()->status())->toBe(WorkflowInstanceStatus::Completed)
        ->and(currentNodeOf($task['instanceId']))->toBe($task['rejectedEnd']->toString())
        ->and(committeeVotes($task['instanceId']))->toBe([
            '1' => ['completed', 'approved'],
            '2' => ['completed', 'rejected'],
            '3' => ['cancelled', null],
        ]);
});

it('does not let an assignee vote twice', function (): void {
    $task = startCommitteeTask(['strategy' => 'all', 'outcome' => 'approved'], ['1', '2']);
    $service = app(WorkflowExecutionService::class);

    $service->completeHumanTask($task['instanceId'], 'approved', '1');

    expect(fn () => $service->completeHumanTask($task['instanceId'], 'approved', '1'))
        ->toThrow(NotAssignedToTask::class)
        ->and(committeeVotes($task['instanceId'])['2'])->toBe(['active', null]);
});

it('keeps waiting and records it when a threshold exceeds the assignees', function (): void {
    $task = startCommitteeTask(['strategy' => 'threshold', 'outcome' => 'approved', 'count' => 3], ['1', '2']);
    $service = app(WorkflowExecutionService::class);

    $service->completeHumanTask($task['instanceId'], 'approved', '1');
    $state = $service->completeHumanTask($task['instanceId'], 'approved', '2');

    $instance = WorkflowInstanceModel::query()->where('public_id', $task['instanceId']->toString())->sole();
    $unreachable = WorkflowHistoryModel::query()->where('workflow_instance_id', $instance->id)->where('event_type', 'human_task.approval_unreachable')->sole();

    expect($state->instance()->status())->toBe(WorkflowInstanceStatus::Waiting)
        ->and($unreachable->data)->toEqual(['required' => 3, 'assigned' => 2]);
});

it('asks every assignee to vote again after a return and resubmission', function (): void {
    $task = startCommitteeTask(['strategy' => 'all', 'outcome' => 'approved'], ['1', '2']);
    $service = app(WorkflowExecutionService::class);

    $service->completeHumanTask($task['instanceId'], 'approved', '1');
    $service->returnForClarification($task['instanceId'], '2', 'Attach the site plan.');
    $service->resubmit($task['instanceId'], 'applicant:9');

    expect(committeeVotes($task['instanceId']))->toBe(['1' => ['active', null], '2' => ['active', null]]);

    $service->completeHumanTask($task['instanceId'], 'approved', '1');
    $state = $service->completeHumanTask($task['instanceId'], 'approved', '2');

    expect($state->instance()->status())->toBe(WorkflowInstanceStatus::Completed);
});

it('reports approval progress for a multi-approval task', function (): void {
    $task = startCommitteeTask(['strategy' => 'threshold', 'outcome' => 'approved', 'count' => 2], ['1', '2', '3']);
    $reader = app(WorkflowInstanceReader::class);

    expect($reader->find($task['instanceId'])?->waitingTasks()[0]->approvals)->toBe(['required' => 2, 'received' => 0]);

    app(WorkflowExecutionService::class)->completeHumanTask($task['instanceId'], 'approved', '2');

    $view = $reader->find($task['instanceId']);
    expect($view?->waitingTasks()[0]->approvals)->toBe(['required' => 2, 'received' => 1])
        ->and($view?->waitingTasks()[0]->assignees)->toBe(['1', '3']);
});
