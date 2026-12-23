<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Application\Contracts\TaskInbox;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\DTOs\OpenTask;
use NavinPrakash\LaravelWorkflow\Application\Services\WorkflowExecutionService;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Services\GraphValidator;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowDefinitionModel;

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    $this->versionId = publishInboxWorkflow();
});

/**
 * Start -> one human task assigned to clerk:1 and director:1 -> end.
 */
function publishInboxWorkflow(): PublicId
{
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());
    $startId = PublicId::fromString((string) Str::uuid7());
    $taskId = PublicId::fromString((string) Str::uuid7());
    $endId = PublicId::fromString((string) Str::uuid7());

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);
    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode($taskId, NodeType::humanTask(), [
        'title' => 'Clerk review',
        'outcomes' => ['approved', 'rejected'],
        'assignees' => [['type' => 'user', 'id' => 'clerk:1'], ['type' => 'user', 'id' => 'director:1']],
    ]));
    $version->addNode(new WorkflowNode($endId, NodeType::end(), []));
    $version->addTransition(new WorkflowTransition(PublicId::fromString((string) Str::uuid7()), $startId, $taskId, TransitionType::Exclusive, []));

    foreach (['approved', 'rejected'] as $outcome) {
        $version->addTransition(new WorkflowTransition(PublicId::fromString((string) Str::uuid7()), $taskId, $endId, TransitionType::Exclusive, ['outcome' => $outcome]));
    }

    $repository = app(WorkflowVersionRepository::class);
    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    return $versionId;
}

function startInboxTask(PublicId $versionId, string $subjectId): PublicId
{
    $service = app(WorkflowExecutionService::class);
    $state = $service->start($versionId, 'application', $subjectId);
    $service->run($state->instance()->id());

    return $state->instance()->id();
}

/**
 * @param  list<OpenTask>  $tasks
 * @return list<string>
 */
function subjectsOf(array $tasks): array
{
    return array_map(fn (OpenTask $task): string => $task->subjectId(), $tasks);
}

it('lists the tasks waiting for an actor with what a task list needs', function (): void {
    $instanceId = startInboxTask($this->versionId, '1001');

    $tasks = app(TaskInbox::class)->openTasksFor('clerk:1');
    $task = $tasks[0];

    expect($tasks)->toHaveCount(1)
        ->and($task->workflowInstanceId()->equals($instanceId))->toBeTrue()
        ->and($task->title())->toBe('Clerk review')
        ->and($task->subjectType())->toBe('application')
        ->and($task->subjectId())->toBe('1001')
        ->and($task->outcomes())->toBe(['approved', 'rejected'])
        ->and($task->assignedAt()->getTimezone()->getName())->toBe('UTC');
});

it('returns an empty list for an actor without tasks', function (): void {
    startInboxTask($this->versionId, '1001');

    expect(app(TaskInbox::class)->openTasksFor('stranger:1'))->toBe([]);
});

it('removes a task from every list once it is decided', function (): void {
    $instanceId = startInboxTask($this->versionId, '1001');
    startInboxTask($this->versionId, '1002');

    app(WorkflowExecutionService::class)->completeHumanTask($instanceId, 'approved', 'clerk:1');

    expect(subjectsOf(app(TaskInbox::class)->openTasksFor('clerk:1')))->toBe(['1002'])
        ->and(subjectsOf(app(TaskInbox::class)->openTasksFor('director:1')))->toBe(['1002']);
});

it('removes cancelled and returned tasks and lists resubmitted ones for the new assignee', function (): void {
    $cancelled = startInboxTask($this->versionId, '1001');
    $returned = startInboxTask($this->versionId, '1002');
    $service = app(WorkflowExecutionService::class);

    $service->cancel($cancelled, 'admin:1', 'Duplicate application.');
    $service->returnForClarification($returned, 'director:1', 'The site plan is missing.');

    expect(app(TaskInbox::class)->openTasksFor('clerk:1'))->toBe([])
        ->and(app(TaskInbox::class)->openTasksFor('director:1'))->toBe([]);

    $service->resubmit($returned, 'applicant:9');

    expect(subjectsOf(app(TaskInbox::class)->openTasksFor('director:1')))->toBe(['1002'])
        ->and(app(TaskInbox::class)->openTasksFor('clerk:1'))->toBe([]);
});

it('pages through tasks oldest first with a cursor', function (): void {
    foreach (['1001', '1002', '1003'] as $subjectId) {
        startInboxTask($this->versionId, $subjectId);
    }

    $inbox = app(TaskInbox::class);
    $firstPage = $inbox->openTasksFor('clerk:1', limit: 2);
    $secondPage = $inbox->openTasksFor('clerk:1', limit: 2, after: $firstPage[1]->assignmentId());

    expect(subjectsOf($firstPage))->toBe(['1001', '1002'])
        ->and(subjectsOf($secondPage))->toBe(['1003']);
});

it('rejects an invalid limit or an unknown cursor', function (int $limit, ?string $after, string $message): void {
    expect(fn () => app(TaskInbox::class)->openTasksFor(
        'clerk:1',
        limit: $limit,
        after: $after === null ? null : PublicId::fromString($after),
    ))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'zero' => [0, null, 'The task inbox limit must be between 1 and 200.'],
    'too many' => [201, null, 'The task inbox limit must be between 1 and 200.'],
    'unknown cursor' => [50, '019a0000-0000-7000-8000-000000000999', 'The task inbox cursor does not exist.'],
]);
