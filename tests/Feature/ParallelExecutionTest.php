<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Application\Contracts\ActionHandler;
use NavinPrakash\LaravelWorkflow\Application\Contracts\ExecutionRepository;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionInput;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionResult;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\HumanTaskNotSpecified;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\HumanTaskNotWaiting;
use NavinPrakash\LaravelWorkflow\Application\Services\ActionHandlerRegistry;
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

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);
    $this->service = app(WorkflowExecutionService::class);
});

function newId(): PublicId
{
    return PublicId::fromString((string) Str::uuid7());
}

/**
 * Add a branch step: a human task for "user:<id>", an action for "action:<id>",
 * or a nested split for a list of those. Returns [first node, last node].
 *
 * @param  string|list<string>  $branch
 * @param  array<string, PublicId>  $tasks  Filled with each user's task node ID.
 * @return array{PublicId, PublicId}
 */
function addParallelBranch(WorkflowVersion $version, string|array $branch, array &$tasks): array
{
    if (is_array($branch)) {
        return addParallelBlock($version, $branch, [], $tasks);
    }

    $id = newId();
    [$kind, $name] = explode(':', $branch, 2);

    $version->addNode($kind === 'user'
        ? new WorkflowNode($id, NodeType::humanTask(), ['outcomes' => ['done'], 'assignees' => [['type' => 'user', 'id' => $name]]])
        : new WorkflowNode($id, NodeType::action(), ['action' => $name]));

    if ($kind === 'user') {
        $tasks[$name] = $id;
    }

    return [$id, $id];
}

/**
 * split -> branches -> join. Returns [split, join].
 *
 * @param  list<string|list<string>>  $branches
 * @param  array<string, mixed>  $join
 * @param  array<string, PublicId>  $tasks
 * @return array{PublicId, PublicId}
 */
function addParallelBlock(WorkflowVersion $version, array $branches, array $join, array &$tasks): array
{
    $splitId = newId();
    $joinId = newId();
    $version->addNode(new WorkflowNode($splitId, NodeType::parallel(), []));
    $version->addNode(new WorkflowNode($joinId, NodeType::join(), $join));

    foreach ($branches as $branch) {
        [$first, $last] = addParallelBranch($version, $branch, $tasks);
        $isTask = is_string($branch) && str_starts_with($branch, 'user:');
        $version->addTransition(new WorkflowTransition(newId(), $splitId, $first, TransitionType::Parallel, []));
        $version->addTransition(new WorkflowTransition(newId(), $last, $joinId, TransitionType::Exclusive, $isTask ? ['outcome' => 'done'] : []));
    }

    return [$splitId, $joinId];
}

/**
 * Start -> parallel block -> end, published and run until it waits.
 *
 * @param  list<string|list<string>>  $branches
 * @param  array<string, mixed>  $join
 * @return array{instanceId: PublicId, tasks: array<string, PublicId>}
 */
function startParallelWorkflow(array $branches, array $join = []): array
{
    $definitionId = newId();
    $versionId = newId();
    $startId = newId();
    $endId = newId();
    $tasks = [];

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Parallel review',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);
    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode($endId, NodeType::end(), []));
    [$splitId, $joinId] = addParallelBlock($version, $branches, $join, $tasks);
    $version->addTransition(new WorkflowTransition(newId(), $startId, $splitId, TransitionType::Exclusive, []));
    $version->addTransition(new WorkflowTransition(newId(), $joinId, $endId, TransitionType::Exclusive, []));

    $repository = app(WorkflowVersionRepository::class);
    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    $service = app(WorkflowExecutionService::class);
    $state = $service->start($versionId, 'application', '1001');

    try {
        $service->run($state->instance()->id());
    } catch (RuntimeException) {
        // A failing branch action is part of some tests.
    }

    return ['instanceId' => $state->instance()->id(), 'tasks' => $tasks];
}

/**
 * @return array<string, string> Token status counts, e.g. ['waiting' => 2].
 */
function tokenStatuses(PublicId $instanceId): array
{
    $counts = [];

    foreach (app(ExecutionRepository::class)->findById($instanceId)->executionTokens() as $token) {
        $counts[$token->status()->value] = ($counts[$token->status()->value] ?? 0) + 1;
    }

    ksort($counts);

    return $counts;
}

function instanceStatus(PublicId $instanceId): WorkflowInstanceStatus
{
    return app(ExecutionRepository::class)->findById($instanceId)->instance()->status();
}

function registerTestAction(string $action, Closure $handle): void
{
    app(ActionHandlerRegistry::class)->register($action, new class($handle) implements ActionHandler
    {
        public function __construct(private Closure $handle) {}

        public function handle(ExecutionInput $input): ExecutionResult
        {
            return ($this->handle)($input);
        }
    });
}

it('waits at every branch and continues once all of them are done', function (): void {
    $workflow = startParallelWorkflow(['user:a', 'user:b']);
    $id = $workflow['instanceId'];

    // The main token waits at the split; one token waits at each task.
    expect(instanceStatus($id))->toBe(WorkflowInstanceStatus::Waiting)
        ->and(tokenStatuses($id))->toBe(['waiting' => 3])
        ->and(fn () => $this->service->completeHumanTask($id, 'done', 'a'))->toThrow(HumanTaskNotSpecified::class);

    $this->service->completeHumanTask($id, 'done', 'a', $workflow['tasks']['a']);

    expect(instanceStatus($id))->toBe(WorkflowInstanceStatus::Waiting);

    $this->service->completeHumanTask($id, 'done', 'b', $workflow['tasks']['b']);

    expect(instanceStatus($id))->toBe(WorkflowInstanceStatus::Completed)
        ->and(lastEventData($id, 'parallel.joined'))->toMatchArray(['arrived' => 2, 'cancelled' => 0]);
});

it('continues after the first branch with an any join and cancels the others', function (): void {
    $workflow = startParallelWorkflow(['user:a', 'user:b'], ['policy' => 'any']);
    $id = $workflow['instanceId'];

    $this->service->completeHumanTask($id, 'done', 'b', $workflow['tasks']['b']);

    expect(instanceStatus($id))->toBe(WorkflowInstanceStatus::Completed)
        ->and(lastEventData($id, 'parallel.joined'))->toMatchArray(['arrived' => 1, 'cancelled' => 1])
        ->and(committeeVotes($id))->toEqual(['b' => ['completed', 'done']])
        ->and(app(ExecutionRepository::class)->findById($id)->taskAssignments()[0]->status()->value)->toBe('cancelled');
});

it('continues once a threshold of branches is done', function (): void {
    $workflow = startParallelWorkflow(['user:a', 'user:b', 'user:c'], ['policy' => 'threshold', 'count' => 2]);
    $id = $workflow['instanceId'];

    $this->service->completeHumanTask($id, 'done', 'a', $workflow['tasks']['a']);

    expect(instanceStatus($id))->toBe(WorkflowInstanceStatus::Waiting);

    $this->service->completeHumanTask($id, 'done', 'c', $workflow['tasks']['c']);

    expect(instanceStatus($id))->toBe(WorkflowInstanceStatus::Completed)
        ->and(lastEventData($id, 'parallel.joined'))->toMatchArray(['arrived' => 2, 'cancelled' => 1]);
});

it('runs action branches right away while human tasks wait', function (): void {
    $calls = 0;
    registerTestAction('tests.check', function () use (&$calls): ExecutionResult {
        $calls++;

        return ExecutionResult::completed();
    });

    $workflow = startParallelWorkflow(['user:a', 'action:tests.check']);

    expect($calls)->toBe(1)
        ->and(instanceStatus($workflow['instanceId']))->toBe(WorkflowInstanceStatus::Waiting);

    // Only one task waits now, so it can be completed without naming it.
    $this->service->completeHumanTask($workflow['instanceId'], 'done', 'a');

    expect(instanceStatus($workflow['instanceId']))->toBe(WorkflowInstanceStatus::Completed);
});

it('fails the workflow and stops the other branches when a branch action fails', function (): void {
    registerTestAction('tests.broken', fn (): never => throw new RuntimeException('Broken'));

    $workflow = startParallelWorkflow(['user:a', 'action:tests.broken']);
    $id = $workflow['instanceId'];

    expect(instanceStatus($id))->toBe(WorkflowInstanceStatus::Failed)
        ->and(tokenStatuses($id))->toBe(['cancelled' => 2, 'failed' => 1])
        ->and(app(ExecutionRepository::class)->findById($id)->taskAssignments()[0]->status()->value)->toBe('cancelled');
});

it('returns the whole workflow from a branch and re-enters only that task on resubmission', function (): void {
    $workflow = startParallelWorkflow(['user:a', 'user:b']);
    $id = $workflow['instanceId'];

    $this->service->returnForClarification($id, 'a', 'Attach the drawings.', $workflow['tasks']['a']);

    expect(instanceStatus($id))->toBe(WorkflowInstanceStatus::Returned)
        ->and(fn () => $this->service->completeHumanTask($id, 'done', 'b', $workflow['tasks']['b']))->toThrow(HumanTaskNotWaiting::class);

    $this->service->resubmit($id, 'applicant:1');
    $this->service->completeHumanTask($id, 'done', 'b', $workflow['tasks']['b']);
    $this->service->completeHumanTask($id, 'done', 'a', $workflow['tasks']['a']);

    expect(instanceStatus($id))->toBe(WorkflowInstanceStatus::Completed);
});

it('runs a parallel block nested inside a branch', function (): void {
    $workflow = startParallelWorkflow([['user:x', 'user:y'], 'user:z']);
    $id = $workflow['instanceId'];

    foreach (['x', 'z', 'y'] as $user) {
        expect(instanceStatus($id))->toBe(WorkflowInstanceStatus::Waiting);

        $this->service->completeHumanTask($id, 'done', $user, $workflow['tasks'][$user]);
    }

    expect(instanceStatus($id))->toBe(WorkflowInstanceStatus::Completed);
});

it('cancels the nested branches when an any join cancels their branch', function (): void {
    $workflow = startParallelWorkflow([['user:x', 'user:y'], 'user:z'], ['policy' => 'any']);
    $id = $workflow['instanceId'];

    $this->service->completeHumanTask($id, 'done', 'z', $workflow['tasks']['z']);

    expect(instanceStatus($id))->toBe(WorkflowInstanceStatus::Completed)
        ->and(tokenStatuses($id))->toBe(['cancelled' => 3, 'completed' => 2]);
});

it('cancels every branch when the workflow is cancelled', function (): void {
    $workflow = startParallelWorkflow(['user:a', 'user:b']);

    $this->service->cancel($workflow['instanceId'], 'admin:1', 'Withdrawn');

    expect(tokenStatuses($workflow['instanceId']))->toBe(['cancelled' => 3]);
});

it('lists every waiting task through the API and needs the task to act on', function (): void {
    allowWorkflowAbilities('workflow.inspect', 'workflow.decide');
    $workflow = startParallelWorkflow(['user:1', 'user:2']);
    $url = API.'/instances/'.$workflow['instanceId']->toString();
    $this->actingAs((new User)->forceFill(['id' => 1]));

    $this->getJson($url)
        ->assertOk()
        ->assertJsonCount(2, 'data.waiting_tasks')
        ->assertJsonPath('data.waiting_tasks.0.node_id', $workflow['tasks']['1']->toString())
        ->assertJsonPath('data.waiting_tasks.0.assigned_to_me', true)
        ->assertJsonPath('data.waiting_tasks.1.assigned_to_me', false);

    $this->postJson($url.'/complete', ['outcome' => 'done'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'task_not_specified');

    $this->postJson($url.'/complete', ['outcome' => 'done', 'node_id' => 'not-an-id'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed');

    $this->postJson($url.'/complete', ['outcome' => 'done', 'node_id' => $workflow['tasks']['1']->toString()])
        ->assertOk()
        ->assertJsonCount(1, 'data.waiting_tasks')
        ->assertJsonPath('data.waiting_tasks.0.node_id', $workflow['tasks']['2']->toString());
});

it('shows no tasks while a branch is returned', function (): void {
    allowWorkflowAbilities('workflow.inspect');
    $workflow = startParallelWorkflow(['user:1', 'user:2']);
    $this->service->returnForClarification($workflow['instanceId'], '1', 'Attach the drawings.', $workflow['tasks']['1']);
    $this->actingAs((new User)->forceFill(['id' => 2]));

    $this->getJson(API.'/instances/'.$workflow['instanceId']->toString())
        ->assertOk()
        ->assertJsonPath('data.status', 'returned')
        ->assertJsonPath('data.waiting_tasks', []);
});
