<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowInstanceReader;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\SeparationOfDutiesViolation;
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
    $this->service = app(WorkflowExecutionService::class);
});

/**
 * Start -> clerk review -> director review -> end. The director review gets
 * the given separation of duties; the clerk review is the task it may exclude.
 *
 * @param  list<string>  $clerks
 * @param  list<string>  $directors
 * @param  array<string, mixed>|null  $rules  Use 'CLERK' in exclude_deciders_of for the clerk review.
 * @return array{instanceId: PublicId}
 */
function startReviewChain(array $clerks, array $directors, ?array $rules, ?string $startedBy = 'applicant:1'): array
{
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());
    [$startId, $clerkId, $directorId, $endId] = array_map(fn (): PublicId => PublicId::fromString((string) Str::uuid7()), range(1, 4));
    $users = fn (array $ids): array => array_map(fn (string $id): array => ['type' => 'user', 'id' => $id], $ids);

    if (isset($rules['exclude_deciders_of'])) {
        $rules['exclude_deciders_of'] = [$clerkId->toString()];
    }

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Review chain',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);
    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode($clerkId, NodeType::humanTask(), ['outcomes' => ['approved'], 'assignees' => $users($clerks)]));
    $version->addNode(new WorkflowNode($directorId, NodeType::humanTask(), ['outcomes' => ['approved'], 'assignees' => $users($directors)]
        + ($rules === null ? [] : ['separation_of_duties' => $rules])));
    $version->addNode(new WorkflowNode($endId, NodeType::end(), []));
    $version->addTransition(new WorkflowTransition(PublicId::fromString((string) Str::uuid7()), $startId, $clerkId, TransitionType::Exclusive, []));
    $version->addTransition(new WorkflowTransition(PublicId::fromString((string) Str::uuid7()), $clerkId, $directorId, TransitionType::Exclusive, ['outcome' => 'approved']));
    $version->addTransition(new WorkflowTransition(PublicId::fromString((string) Str::uuid7()), $directorId, $endId, TransitionType::Exclusive, ['outcome' => 'approved']));

    $repository = app(WorkflowVersionRepository::class);
    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    $service = app(WorkflowExecutionService::class);
    $state = $service->start($versionId, 'application', '1001', startedBy: $startedBy);
    $service->run($state->instance()->id());

    return ['instanceId' => $state->instance()->id()];
}

function waitingAssignees(PublicId $instanceId): array
{
    return app(WorkflowInstanceReader::class)->find($instanceId)->waitingTasks()[0]->assignees ?? [];
}

it('records who started the workflow as the actor of its start', function (): void {
    $chain = startReviewChain(['clerk:1'], ['director:1'], null);

    expect(lastEventData($chain['instanceId'], 'workflow.started'))->toHaveKey('subject_id', '1001')
        ->and(eventActors($chain['instanceId'], 'workflow.started'))->toBe(['applicant:1']);
});

it('leaves the starter out of an excluding task and records it', function (): void {
    $chain = startReviewChain(['clerk:1'], ['director:1', 'applicant:1'], ['exclude_starter' => true]);

    $this->service->completeHumanTask($chain['instanceId'], 'approved', 'clerk:1');

    expect(waitingAssignees($chain['instanceId']))->toBe(['director:1'])
        ->and(lastEventData($chain['instanceId'], 'human_task.assignee_excluded'))->toEqual(['assignee' => 'applicant:1', 'rule' => 'exclude_starter']);
});

it('leaves out whoever decided an excluded earlier task', function (): void {
    $chain = startReviewChain(['clerk:1', 'clerk:2'], ['clerk:1', 'director:1'], ['exclude_deciders_of' => ['CLERK']]);

    $this->service->completeHumanTask($chain['instanceId'], 'approved', 'clerk:1');

    expect(waitingAssignees($chain['instanceId']))->toBe(['director:1'])
        ->and(lastEventData($chain['instanceId'], 'human_task.assignee_excluded'))->toEqual(['assignee' => 'clerk:1', 'rule' => 'exclude_deciders_of']);
});

it('counts both a delegate and the assignee they decided for as deciders', function (): void {
    $chain = startReviewChain(['clerk:1'], ['clerk:1', 'deputy:1', 'director:1'], ['exclude_deciders_of' => ['CLERK']]);

    $this->service->delegateTask($chain['instanceId'], 'clerk:1', 'deputy:1', 'On leave');
    $this->service->completeHumanTask($chain['instanceId'], 'approved', 'deputy:1');

    expect(waitingAssignees($chain['instanceId']))->toBe(['director:1']);
});

it('refuses to move a task to someone the rules exclude', function (Closure $move, string $message): void {
    $chain = startReviewChain(['clerk:1'], ['director:1'], ['exclude_starter' => true, 'exclude_deciders_of' => ['CLERK']]);
    $this->service->completeHumanTask($chain['instanceId'], 'approved', 'clerk:1');

    expect(fn () => $move($this->service, $chain['instanceId']))
        ->toThrow(SeparationOfDutiesViolation::class, $message);
})->with([
    'reassign to the earlier decider' => [
        fn ($service, $id) => $service->reassignTask($id, 'director:1', 'clerk:1', 'admin:1', 'Busy'),
        '"clerk:1" decided an earlier task and may not decide this one.',
    ],
    'delegate to the starter' => [
        fn ($service, $id) => $service->delegateTask($id, 'director:1', 'applicant:1', 'Busy'),
        '"applicant:1" started this workflow and may not decide this task.',
    ],
    'add the earlier decider' => [
        fn ($service, $id) => $service->addAssignee($id, 'clerk:1', 'admin:1', 'Second opinion'),
        '"clerk:1" decided an earlier task and may not decide this one.',
    ],
]);

it('excludes nobody when a task sets no rules', function (): void {
    $chain = startReviewChain(['clerk:1'], ['clerk:1', 'applicant:1'], null);

    $this->service->completeHumanTask($chain['instanceId'], 'approved', 'clerk:1');

    expect(waitingAssignees($chain['instanceId']))->toBe(['clerk:1', 'applicant:1']);
});

it('cannot exclude a starter it does not know', function (): void {
    $chain = startReviewChain(['clerk:1'], ['applicant:1'], ['exclude_starter' => true], startedBy: null);

    $this->service->completeHumanTask($chain['instanceId'], 'approved', 'clerk:1');

    expect(waitingAssignees($chain['instanceId']))->toBe(['applicant:1']);
});
