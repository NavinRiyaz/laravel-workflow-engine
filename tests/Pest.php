<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Application\Contracts\ExecutionRepository;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\Services\WorkflowExecutionService;
use NavinPrakash\LaravelWorkflow\Application\UseCases\CreateDraftVersion;
use NavinPrakash\LaravelWorkflow\Application\UseCases\CreateWorkflowDefinition;
use NavinPrakash\LaravelWorkflow\Application\UseCases\PublishWorkflowVersion;
use NavinPrakash\LaravelWorkflow\Application\UseCases\SaveDraftGraph;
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
use NavinPrakash\LaravelWorkflow\Tests\TestCase;

/** The package API under its default prefix. */
const API = '/api/workflow/v1';

pest()
    ->extend(TestCase::class)
    ->in('Feature');

/**
 * A unique workflow key for tests that store definitions directly (ADR-077).
 */
function testWorkflowKey(): string
{
    static $sequence = 0;

    return 'test_workflow_'.++$sequence;
}

/**
 * A version number that no other stored test version uses.
 */
function testVersionNumber(): int
{
    static $sequence = 0;

    return ++$sequence;
}

/**
 * Start -> human task (approved/rejected) -> end, in the designer's JSON shape.
 *
 * @return array{nodes: list<array<string, mixed>>, transitions: list<array<string, mixed>>}
 */
function designerGraph(): array
{
    [$start, $task, $end] = [(string) Str::uuid7(), (string) Str::uuid7(), (string) Str::uuid7()];

    return [
        'nodes' => [
            ['id' => $start, 'type' => 'core.start'],
            ['id' => $task, 'type' => 'core.human_task', 'configuration' => [
                'title' => 'Clerk review',
                'outcomes' => ['approved', 'rejected'],
                'assignees' => [['type' => 'user', 'id' => '42']],
            ]],
            ['id' => $end, 'type' => 'core.end'],
        ],
        'transitions' => [
            ['id' => (string) Str::uuid7(), 'source' => $start, 'target' => $task, 'type' => 'exclusive'],
            ['id' => (string) Str::uuid7(), 'source' => $task, 'target' => $end, 'type' => 'exclusive', 'configuration' => ['outcome' => 'approved']],
            ['id' => (string) Str::uuid7(), 'source' => $task, 'target' => $end, 'type' => 'exclusive', 'configuration' => ['outcome' => 'rejected']],
        ],
    ];
}

/**
 * Create a workflow and publish a first version with the designer graph.
 */
function publishFirstVersion(string $key): PublicId
{
    app(CreateWorkflowDefinition::class)->execute($key, 'Licence application');

    $draft = app(CreateDraftVersion::class)->execute($key);
    app(SaveDraftGraph::class)->execute($draft->id(), 0, designerGraph());
    app(PublishWorkflowVersion::class)->execute($draft->id());

    return $draft->id();
}

function allowWorkflowAbilities(string ...$abilities): void
{
    foreach ($abilities as $ability) {
        Gate::define($ability, fn (): bool => true);
    }
}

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

/**
 * @return list<?string> The actor of each event of the given type, oldest first.
 */
function eventActors(PublicId $instanceId, string $type): array
{
    $instance = WorkflowInstanceModel::query()->where('public_id', $instanceId->toString())->sole();

    return WorkflowHistoryModel::query()
        ->where('workflow_instance_id', $instance->id)
        ->where('event_type', $type)
        ->orderBy('id')
        ->pluck('actor')
        ->all();
}
