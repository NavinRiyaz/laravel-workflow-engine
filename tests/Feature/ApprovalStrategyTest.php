<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Application\Contracts\ExecutionRepository;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowInstanceReader;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\NotAssignedToTask;
use NavinPrakash\LaravelWorkflow\Application\Services\WorkflowExecutionService;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowInstanceStatus;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Services\GraphValidator;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowDefinitionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowHistoryModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowInstanceModel;

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);
});

/**
 * Start -> committee task (approved -> approved end, rejected -> rejected end),
 * assigned to the given users, then start it.
 *
 * @param  array<string, mixed>  $approval
 * @param  list<string>  $members
 * @return array{instanceId: PublicId, approvedEnd: PublicId, rejectedEnd: PublicId}
 */
function startCommitteeTask(array $approval, array $members): array
{
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());
    $ids = array_map(fn (): PublicId => PublicId::fromString((string) Str::uuid7()), range(1, 4));
    [$startId, $taskId, $approvedEnd, $rejectedEnd] = $ids;

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Committee workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);
    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode($taskId, NodeType::humanTask(), [
        'outcomes' => ['approved', 'rejected'],
        'assignees' => array_map(fn (string $member): array => ['type' => 'user', 'id' => $member], $members),
        'approval' => $approval,
    ]));
    $version->addNode(new WorkflowNode($approvedEnd, NodeType::end(), []));
    $version->addNode(new WorkflowNode($rejectedEnd, NodeType::end(), []));
    $version->addTransition(new WorkflowTransition(PublicId::fromString((string) Str::uuid7()), $startId, $taskId, TransitionType::Exclusive, []));
    $version->addTransition(new WorkflowTransition(PublicId::fromString((string) Str::uuid7()), $taskId, $approvedEnd, TransitionType::Exclusive, ['outcome' => 'approved']));
    $version->addTransition(new WorkflowTransition(PublicId::fromString((string) Str::uuid7()), $taskId, $rejectedEnd, TransitionType::Exclusive, ['outcome' => 'rejected']));

    $repository = app(WorkflowVersionRepository::class);
    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    $service = app(WorkflowExecutionService::class);
    $state = $service->start($versionId, 'application', '1001');
    $service->run($state->instance()->id());

    return ['instanceId' => $state->instance()->id(), 'approvedEnd' => $approvedEnd, 'rejectedEnd' => $rejectedEnd];
}

/**
 * @return array<string, array{string, ?string}> Assignee => [status, outcome] for the latest task execution.
 */
function committeeVotes(PublicId $instanceId): array
{
    $assignments = app(ExecutionRepository::class)->findById($instanceId)->taskAssignments();
    // Assignments load in creation order, so the last one belongs to the latest task execution.
    $latest = array_last($assignments)->nodeExecutionId();
    $votes = [];

    foreach ($assignments as $assignment) {
        if ($assignment->nodeExecutionId()->equals($latest)) {
            $votes[$assignment->assignee()] = [$assignment->status()->value, $assignment->outcome()];
        }
    }

    return $votes;
}

/**
 * @return list<string>
 */
function committeeEventTypes(PublicId $instanceId): array
{
    $instance = WorkflowInstanceModel::query()->where('public_id', $instanceId->toString())->sole();

    return WorkflowHistoryModel::query()->where('workflow_instance_id', $instance->id)->orderBy('id')->pluck('event_type')->all();
}

function currentNodeOf(PublicId $instanceId): string
{
    $state = app(ExecutionRepository::class)->findById($instanceId);

    return $state->executionTokens()[0]->currentWorkflowNodeId()->toString();
}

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

    expect($reader->find($task['instanceId'])?->approvals())->toBe(['required' => 2, 'received' => 0]);

    app(WorkflowExecutionService::class)->completeHumanTask($task['instanceId'], 'approved', '2');

    $view = $reader->find($task['instanceId']);
    expect($view?->approvals())->toBe(['required' => 2, 'received' => 1])
        ->and($view?->assignees())->toBe(['1', '3']);
});
