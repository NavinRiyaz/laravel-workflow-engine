<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionState;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ExecutionConcurrencyException;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Aggregates\WorkflowInstance;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\ExecutionToken;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\NodeExecution;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\ExecutionTokenStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\NodeExecutionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowInstanceStatus;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\ExecutionTokenModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\NodeExecutionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowDefinitionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowInstanceModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowNodeModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowVersionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Repositories\EloquentExecutionRepository;

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    $definition = WorkflowDefinitionModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'status' => 'active',
    ]);

    $version = WorkflowVersionModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'workflow_definition_id' => $definition->getKey(),
        'status' => 'published',
        'revision' => 1,
    ]);

    $startNode = WorkflowNodeModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $version->getKey(),
        'type' => 'core.start',
        'configuration' => [],
    ]);

    $endNode = WorkflowNodeModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $version->getKey(),
        'type' => 'core.end',
        'configuration' => [],
    ]);

    $this->workflowVersionId = PublicId::fromString(
        (string) $version->public_id
    );

    $this->startNodeId = PublicId::fromString(
        (string) $startNode->public_id
    );

    $this->endNodeId = PublicId::fromString(
        (string) $endNode->public_id
    );

    $this->repository = new EloquentExecutionRepository;
});

/**
 * Build a new execution state for the prepared published workflow.
 */
function makeExecutionState(
    PublicId $workflowVersionId,
    PublicId $nodeId,
    ?PublicId $instanceId = null,
): ExecutionState {
    $instanceId ??= PublicId::fromString((string) Str::uuid7());

    $instance = new WorkflowInstance(
        id: $instanceId,
        workflowVersionId: $workflowVersionId,
        subjectType: 'App\\Models\\Application',
        subjectId: 'application-1001',
    );

    $nodeExecution = NodeExecution::create(
        id: PublicId::fromString((string) Str::uuid7()),
        workflowInstanceId: $instanceId,
        workflowNodeId: $nodeId,
    );

    $token = ExecutionToken::create(
        id: PublicId::fromString((string) Str::uuid7()),
        workflowInstanceId: $instanceId,
        initialWorkflowNodeId: $nodeId,
    );

    return new ExecutionState(
        instance: $instance,
        nodeExecutions: [$nodeExecution],
        executionTokens: [$token],
    );
}

it('creates and reconstitutes a complete workflow execution', function (): void {
    $state = makeExecutionState(
        $this->workflowVersionId,
        $this->startNodeId,
    );

    $created = $this->repository->create($state);

    expect($created->revision())->toBe(0)
        ->and($created->instance()->status())
        ->toBe(WorkflowInstanceStatus::Pending)
        ->and($created->nodeExecutions())
        ->toHaveCount(1)
        ->and($created->executionTokens())
        ->toHaveCount(1)
        ->and($created->nodeExecutions()[0]->status())
        ->toBe(NodeExecutionStatus::Pending)
        ->and($created->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Created);

    $restored = $this->repository->findById(
        $created->instance()->id()
    );

    expect($restored)->not->toBeNull()
        ->and($restored->instance()->id()->toString())
        ->toBe($created->instance()->id()->toString())
        ->and($restored->instance()->workflowVersionId()->toString())
        ->toBe($this->workflowVersionId->toString())
        ->and($restored->revision())->toBe(0)
        ->and($restored->nodeExecutions())->toHaveCount(1)
        ->and($restored->nodeExecutions()[0]->output())
        ->toBe([])
        ->and($restored->executionTokens())->toHaveCount(1);
});

it('updates execution state atomically and increments its revision', function (): void {
    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $created->instance()->start();

    $output = [
        'verified' => true,
        'application' => [
            'id' => 'APP-1001',
            'status' => 'approved',
            'metadata' => [
                'reviewed_by' => 'admin',
            ],
        ],
    ];

    $created->nodeExecutions()[0]->start();
    $created->nodeExecutions()[0]->complete($output);

    $created->executionTokens()[0]->ready();
    $created->executionTokens()[0]->start();

    $saved = $this->repository->save($created, 0);

    expect($saved->revision())->toBe(1)
        ->and($saved->instance()->status())
        ->toBe(WorkflowInstanceStatus::Running)
        ->and($saved->nodeExecutions()[0]->status())
        ->toBe(NodeExecutionStatus::Completed)
        ->and($saved->nodeExecutions()[0]->output())
        ->toBe($output)
        ->and($saved->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Running);

    $instanceModel = WorkflowInstanceModel::query()
        ->where('public_id', $saved->instance()->id()->toString())
        ->firstOrFail();

    expect((int) $instanceModel->execution_revision)->toBe(1)
        ->and(NodeExecutionModel::query()->count())->toBe(1)
        ->and(ExecutionTokenModel::query()->count())->toBe(1);
});

it('rejects stale execution state without overwriting newer changes', function (): void {
    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $instanceId = $created->instance()->id();

    $stateA = $this->repository->findById($instanceId);
    $stateB = $this->repository->findById($instanceId);

    expect($stateA)->not->toBeNull()
        ->and($stateB)->not->toBeNull()
        ->and($stateA->revision())->toBe(0)
        ->and($stateB->revision())->toBe(0);

    $stateA->instance()->start();

    $this->repository->save($stateA, 0);

    $stateB->instance()->start();

    expect(fn () => $this->repository->save($stateB, 0))
        ->toThrow(ExecutionConcurrencyException::class);

    $persisted = $this->repository->findById($instanceId);

    expect($persisted->revision())->toBe(1)
        ->and($persisted->instance()->status())
        ->toBe(WorkflowInstanceStatus::Running);
});

it('rolls back execution creation when a node reference is invalid', function (): void {
    $state = makeExecutionState(
        $this->workflowVersionId,
        PublicId::fromString((string) Str::uuid7()),
    );

    expect(fn () => $this->repository->create($state))
        ->toThrow(LogicException::class);

    expect(
        WorkflowInstanceModel::query()
            ->where('public_id', $state->instance()->id()->toString())
            ->exists()
    )->toBeFalse();
});

it('persists and restores output from a waiting node execution', function (): void {
    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $output = [
        'approval_required' => true,
        'request' => [
            'reference' => 'APP-1001',
            'required_action' => 'manager_approval',
        ],
    ];

    $created->instance()->start();

    $nodeExecution = $created->nodeExecutions()[0];

    $nodeExecution->start();
    $nodeExecution->wait($output);

    $saved = $this->repository->save($created, 0);

    expect($saved->revision())->toBe(1)
        ->and($saved->nodeExecutions()[0]->status())
        ->toBe(NodeExecutionStatus::Waiting)
        ->and($saved->nodeExecutions()[0]->output())
        ->toBe($output);
});
