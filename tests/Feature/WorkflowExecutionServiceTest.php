<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Application\Contracts\ActionHandler;
use NavinPrakash\LaravelWorkflow\Application\Contracts\AssigneeResolver;
use NavinPrakash\LaravelWorkflow\Application\Contracts\Clock;
use NavinPrakash\LaravelWorkflow\Application\Contracts\ExecutionRepository;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionInput;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionResult;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ExecutionTokenOwnershipException;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\HumanTaskNotWaiting;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\InvalidHumanTaskOutcome;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\LoopLimitReached;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\NotAssignedToTask;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\UnresolvableAssignmentTarget;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowNotReturned;
use NavinPrakash\LaravelWorkflow\Application\Services\ActionHandlerRegistry;
use NavinPrakash\LaravelWorkflow\Application\Services\WorkflowExecutionService;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Aggregates\WorkflowInstance;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\ExecutionTokenStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\NodeExecutionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowInstanceStatus;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Services\GraphValidator;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\AssignmentTarget;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;
use NavinPrakash\LaravelWorkflow\Infrastructure\Assignment\UserAssigneeResolver;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\ExecutionTokenModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\NodeExecutionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\OutboxMessageModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowDefinitionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowHistoryModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowInstanceModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowNodeModel;

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    // Everyone these tests act as belongs to the "reviewers" role.
    app()->instance(AssigneeResolver::class, new class implements AssigneeResolver
    {
        public function resolve(AssignmentTarget $target, WorkflowInstance $instance): array
        {
            return $target->type() === 'role' && $target->id() === 'reviewers'
                ? ['clerk:1', 'director:1', 'user:1', 'user:2', 'user:3', 'user:42']
                : [$target->id()];
        }
    });
});

it('executes a published workflow from start to end and persists its results', function (): void {
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());

    $startId = PublicId::fromString((string) Str::uuid7());
    $taskId = PublicId::fromString((string) Str::uuid7());
    $endId = PublicId::fromString((string) Str::uuid7());

    $clock = new class implements Clock
    {
        public DateTimeImmutable $current;

        public function __construct()
        {
            $this->current = new DateTimeImmutable(
                '2026-11-29T10:00:00+00:00',
            );
        }

        public function now(): DateTimeImmutable
        {
            return $this->current;
        }

        public function advance(int $seconds): void
        {
            $this->current = $this->current->modify(
                sprintf('+%d seconds', $seconds),
            );
        }
    };

    app()->instance(Clock::class, $clock);

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode(
        $startId,
        NodeType::start(),
        [],
    ));

    $version->addNode(new WorkflowNode(
        $taskId,
        NodeType::action(),
        ['action' => 'tests.task', 'label' => 'Approve application'],
    ));

    $version->addNode(new WorkflowNode(
        $endId,
        NodeType::end(),
        [],
    ));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $taskId,
        TransitionType::Exclusive,
        [],
    ));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $taskId,
        $endId,
        TransitionType::Exclusive,
        [],
    ));

    $versionRepository = app(WorkflowVersionRepository::class);

    $version = $versionRepository->save($version);

    $version->publish((new GraphValidator)->validate($version));

    $versionRepository->save($version);

    $handler = new class($clock) implements ActionHandler
    {
        public function __construct(
            private Clock $clock,
        ) {}

        public function handle(ExecutionInput $input): ExecutionResult
        {
            expect($input->context()->data())
                ->toBe(['application_id' => 1001]);

            $nodeExecutionModel = NodeExecutionModel::query()
                ->where('public_id', $input->nodeExecutionId()->toString())
                ->firstOrFail();

            expect($nodeExecutionModel->status)
                ->toBe(NodeExecutionStatus::Running->value);

            $this->clock->advance(30);

            $heartbeatState = app(WorkflowExecutionService::class)->heartbeat(
                instanceId: $input->workflowInstanceId(),
                tokenId: $input->tokenId(),
                claimId: $input->claimId(),
            );

            $lease = $heartbeatState->executionTokens()[0]->lease();

            expect($lease)
                ->not->toBeNull()
                ->and($lease->claimId()->toString())
                ->toBe($input->claimId()->toString())
                ->and($lease->attemptCount())
                ->toBe(1)
                ->and($lease->heartbeatAt()->getTimestamp())
                ->toBe($this->clock->now()->getTimestamp())
                ->and($lease->expiresAt()->getTimestamp())
                ->toBe($this->clock->now()->modify('+60 seconds')->getTimestamp());

            return ExecutionResult::completed(
                output: [
                    'approved' => true,
                    'reviewer' => 'test-reviewer',
                ],
                contextData: [
                    'application_id' => 1001,
                    'approved' => true,
                ],
            );
        }
    };

    $registry = app(ActionHandlerRegistry::class);

    $registry->register('tests.task', $handler);

    $service = app(WorkflowExecutionService::class);

    $initialState = $service->start(
        workflowVersionId: $versionId,
        subjectType: 'application',
        subjectId: '1001',
        context: [
            'application_id' => 1001,
        ],
    );

    expect($initialState->instance()->status())
        ->toBe(WorkflowInstanceStatus::Pending);

    $finalState = $service->run(
        $initialState->instance()->id(),
    );

    expect($finalState->instance()->status())
        ->toBe(WorkflowInstanceStatus::Completed)
        // MySQL does not keep JSON object key order, so compare without it.
        ->and($finalState->instance()->executionContext()->data())
        ->toEqual([
            'application_id' => 1001,
            'approved' => true,
        ])
        ->and($finalState->instance()->executionContext()->version())
        ->toBe(1)
        ->and($finalState->nodeExecutions())
        ->toHaveCount(3)
        ->and($finalState->executionTokens())
        ->toHaveCount(1)
        ->and($finalState->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Completed);

    $completedNodes = array_filter(
        $finalState->nodeExecutions(),
        fn ($execution): bool => $execution->status() === NodeExecutionStatus::Completed,
    );

    expect($completedNodes)->toHaveCount(3);

    $taskExecution = collect($finalState->nodeExecutions())
        ->first(
            fn ($execution): bool => $execution->workflowNodeId()->equals($taskId),
        );

    expect($taskExecution)
        ->not->toBeNull()
        // MySQL does not keep JSON object key order, so compare without it.
        ->and($taskExecution->output())
        ->toEqual([
            'approved' => true,
            'reviewer' => 'test-reviewer',
        ]);

    $instanceModel = WorkflowInstanceModel::query()
        ->where('public_id', $initialState->instance()->id()->toString())
        ->firstOrFail();

    expect($instanceModel->status)
        ->toBe(WorkflowInstanceStatus::Completed->value)
        // MySQL does not keep JSON object key order, so compare without it.
        ->and($instanceModel->context)
        ->toEqual([
            'application_id' => 1001,
            'approved' => true,
        ]);

    expect(NodeExecutionModel::query()
        ->where('workflow_instance_id', $instanceModel->getKey())
        ->count())->toBe(3);

    expect(NodeExecutionModel::query()
        ->where('workflow_instance_id', $instanceModel->getKey())
        ->where('status', NodeExecutionStatus::Completed->value)
        ->count())->toBe(3);

    expect(NodeExecutionModel::query()
        ->where('workflow_instance_id', $instanceModel->getKey())
        ->where('workflow_node_id', function ($query) use ($taskId): void {
            $query->select('id')
                ->from((new WorkflowNodeModel)->getTable())
                ->where('public_id', $taskId->toString());
        })
        ->value('output'))->toBe([
            'approved' => true,
            'reviewer' => 'test-reviewer',
        ]);

    expect(ExecutionTokenModel::query()
        ->where('workflow_instance_id', $instanceModel->getKey())
        ->value('status'))->toBe(ExecutionTokenStatus::Completed->value);
});

it('waits for a task and resumes it until completion', function (): void {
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
    $version->addNode(new WorkflowNode($taskId, NodeType::action(), ['action' => 'tests.approval']));
    $version->addNode(new WorkflowNode($endId, NodeType::end(), []));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $taskId,
        TransitionType::Exclusive,
        [],
    ));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $taskId,
        $endId,
        TransitionType::Exclusive,
        [],
    ));

    $repository = app(WorkflowVersionRepository::class);

    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    $handler = new class implements ActionHandler
    {
        public int $calls = 0;

        public function handle(ExecutionInput $input): ExecutionResult
        {
            $this->calls++;

            if ($this->calls === 1) {
                return ExecutionResult::waiting([
                    'approval_status' => 'pending',
                ]);
            }

            return ExecutionResult::completed([
                'approval_status' => 'approved',
            ]);
        }
    };

    app(ActionHandlerRegistry::class)->register(
        'tests.approval',
        $handler,
    );

    $service = app(WorkflowExecutionService::class);

    $initialState = $service->start(
        $versionId,
        'application',
        '2001',
    );

    $waitingState = $service->run($initialState->instance()->id());

    expect($waitingState->instance()->status())
        ->toBe(WorkflowInstanceStatus::Waiting)
        ->and($waitingState->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Waiting)
        ->and($handler->calls)
        ->toBe(1);

    $waitingNode = collect($waitingState->nodeExecutions())
        ->first(fn ($execution): bool => $execution->workflowNodeId()->equals($taskId));

    expect($waitingNode->status())
        ->toBe(NodeExecutionStatus::Waiting)
        ->and($waitingNode->output())
        ->toBe(['approval_status' => 'pending']);

    $resumedState = $service->resume(
        $initialState->instance()->id(),
    );

    expect($resumedState->instance()->status())
        ->toBe(WorkflowInstanceStatus::Completed)
        ->and($resumedState->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Completed)
        ->and($handler->calls)
        ->toBe(2);

    $completedTask = collect($resumedState->nodeExecutions())
        ->first(fn ($execution): bool => $execution->workflowNodeId()->equals($taskId));

    expect($completedTask->status())
        ->toBe(NodeExecutionStatus::Completed)
        ->and($completedTask->output())
        ->toBe(['approval_status' => 'approved']);

    $persistedInstance = WorkflowInstanceModel::query()
        ->where('public_id', $initialState->instance()->id()->toString())
        ->firstOrFail();

    expect($persistedInstance->status)
        ->toBe(WorkflowInstanceStatus::Completed->value);

    expect(NodeExecutionModel::query()
        ->where('workflow_instance_id', $persistedInstance->getKey())
        ->where('status', NodeExecutionStatus::Completed->value)
        ->count())->toBe(3);
});

it('marks the workflow as failed when a node handler throws an exception', function (): void {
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
    $version->addNode(new WorkflowNode($taskId, NodeType::action(), ['action' => 'tests.failing']));
    $version->addNode(new WorkflowNode($endId, NodeType::end(), []));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $taskId,
        TransitionType::Exclusive,
        [],
    ));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $taskId,
        $endId,
        TransitionType::Exclusive,
        [],
    ));

    $repository = app(WorkflowVersionRepository::class);

    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    $handler = new class implements ActionHandler
    {
        public function handle(ExecutionInput $input): ExecutionResult
        {
            throw new RuntimeException('Simulated approval service failure.');
        }
    };

    app(ActionHandlerRegistry::class)->register(
        'tests.failing',
        $handler,
    );

    $service = app(WorkflowExecutionService::class);

    $initialState = $service->start(
        $versionId,
        'application',
        '3001',
    );

    expect(fn () => $service->run($initialState->instance()->id()))
        ->toThrow(RuntimeException::class, 'Simulated approval service failure.');

    $persistedInstance = WorkflowInstanceModel::query()
        ->where('public_id', $initialState->instance()->id()->toString())
        ->firstOrFail();

    expect($persistedInstance->status)
        ->toBe(WorkflowInstanceStatus::Failed->value);

    $failedNode = NodeExecutionModel::query()
        ->where('workflow_instance_id', $persistedInstance->getKey())
        ->where('status', NodeExecutionStatus::Failed->value)
        ->first();

    expect($failedNode)->not->toBeNull();

    $failedToken = ExecutionTokenModel::query()
        ->where('workflow_instance_id', $persistedInstance->getKey())
        ->where('status', ExecutionTokenStatus::Failed->value)
        ->first();

    expect($failedToken)->not->toBeNull();
});

it('fails safely when no conditional transition matches', function (): void {
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());

    $startId = PublicId::fromString((string) Str::uuid7());
    $taskId = PublicId::fromString((string) Str::uuid7());
    $approvedEndId = PublicId::fromString((string) Str::uuid7());
    $rejectedEndId = PublicId::fromString((string) Str::uuid7());

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode($taskId, NodeType::action(), ['action' => 'tests.branching']));
    $version->addNode(new WorkflowNode($approvedEndId, NodeType::end(), []));
    $version->addNode(new WorkflowNode($rejectedEndId, NodeType::end(), []));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $taskId,
        TransitionType::Exclusive,
        [],
    ));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $taskId,
        $approvedEndId,
        TransitionType::Exclusive,
        ['condition' => ['field' => 'decision', 'operator' => 'equals', 'value' => 'approved']],
    ));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $taskId,
        $rejectedEndId,
        TransitionType::Exclusive,
        ['condition' => ['field' => 'decision', 'operator' => 'equals', 'value' => 'rejected']],
    ));

    $repository = app(WorkflowVersionRepository::class);

    $version = $repository->save($version);

    $validationResult = (new GraphValidator)->validate($version);

    $version->publish($validationResult);

    $repository->save($version);

    $handler = new class implements ActionHandler
    {
        public function handle(ExecutionInput $input): ExecutionResult
        {
            return ExecutionResult::completed([
                'processed' => true,
            ]);
        }
    };

    app(ActionHandlerRegistry::class)->register(
        'tests.branching',
        $handler,
    );

    $service = app(WorkflowExecutionService::class);

    $initialState = $service->start(
        $versionId,
        'application',
        '4001',
    );

    expect(fn () => $service->run($initialState->instance()->id()))
        ->toThrow(
            LogicException::class,
            'No conditional workflow transition matches and no fallback transition exists.',
        );

    $persistedInstance = WorkflowInstanceModel::query()
        ->where('public_id', $initialState->instance()->id()->toString())
        ->firstOrFail();

    expect($persistedInstance->status)
        ->toBe(WorkflowInstanceStatus::Failed->value);

    $failedToken = ExecutionTokenModel::query()
        ->where('workflow_instance_id', $persistedInstance->getKey())
        ->firstOrFail();

    expect($failedToken->status)
        ->toBe(ExecutionTokenStatus::Failed->value);

    $nodeExecutions = NodeExecutionModel::query()
        ->where('workflow_instance_id', $persistedInstance->getKey())
        ->get();

    expect($nodeExecutions)->toHaveCount(2);

    $completedTask = $nodeExecutions->firstWhere(
        'status',
        NodeExecutionStatus::Completed->value,
    );

    expect($completedTask)->not->toBeNull();
});

it('recovers an expired worker claim and rejects the stale worker result', function (): void {
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());

    $startId = PublicId::fromString((string) Str::uuid7());
    $taskId = PublicId::fromString((string) Str::uuid7());
    $endId = PublicId::fromString((string) Str::uuid7());

    $clock = new class implements Clock
    {
        public DateTimeImmutable $current;

        public function __construct()
        {
            $this->current = new DateTimeImmutable(
                '2026-11-30T10:00:00+00:00',
            );
        }

        public function now(): DateTimeImmutable
        {
            return $this->current;
        }

        public function advance(int $seconds): void
        {
            $this->current = $this->current->modify(
                sprintf('+%d seconds', $seconds),
            );
        }
    };

    app()->instance(Clock::class, $clock);

    config([
        'laravel-workflow.execution.lease_duration_seconds' => 60,
        'laravel-workflow.execution.max_attempts' => 3,
    ]);

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode(
        $taskId,
        NodeType::action(),
        ['action' => 'tests.recoverable'],
    ));
    $version->addNode(new WorkflowNode($endId, NodeType::end(), []));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $taskId,
        TransitionType::Exclusive,
        [],
    ));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $taskId,
        $endId,
        TransitionType::Exclusive,
        [],
    ));

    $versionRepository = app(WorkflowVersionRepository::class);

    $version = $versionRepository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $versionRepository->save($version);

    $handler = new class($clock) implements ActionHandler
    {
        public int $calls = 0;

        public array $claimIds = [];

        public function __construct(
            private Clock $clock,
        ) {}

        public function handle(ExecutionInput $input): ExecutionResult
        {
            $this->calls++;

            $this->claimIds[] = $input->claimId()->toString();

            if ($this->calls === 1) {
                // Simulate a worker whose lease expires during execution.
                $this->clock->advance(61);

                return ExecutionResult::completed(
                    output: ['attempt' => 1],
                    contextData: [
                        'application_id' => 5001,
                        'stale_result' => true,
                    ],
                );
            }

            // Confirm that the recovered claim owns the token.
            $tokenModel = ExecutionTokenModel::query()
                ->where('public_id', $input->tokenId()->toString())
                ->firstOrFail();

            expect($tokenModel->attempt_count)
                ->toBe(2)
                ->and($tokenModel->claim_id)
                ->toBe($input->claimId()->toString());

            return ExecutionResult::completed(
                output: ['attempt' => 2],
                contextData: [
                    'application_id' => 5001,
                    'recovered_result' => true,
                ],
            );
        }
    };

    app(ActionHandlerRegistry::class)->register(
        'tests.recoverable',
        $handler,
    );

    $service = app(WorkflowExecutionService::class);

    $initialState = $service->start(
        workflowVersionId: $versionId,
        subjectType: 'application',
        subjectId: '5001',
        context: ['application_id' => 5001],
    );

    $instanceId = $initialState->instance()->id();

    // The first handler returns, but its expired claim cannot persist.
    expect(fn () => $service->run($instanceId))
        ->toThrow(ExecutionTokenOwnershipException::class);

    $persistedInstance = WorkflowInstanceModel::query()
        ->where('public_id', $instanceId->toString())
        ->firstOrFail();

    // The stale result must not have been committed.
    expect($persistedInstance->context)
        ->toBe(['application_id' => 5001])
        ->and($persistedInstance->status)
        ->toBe(WorkflowInstanceStatus::Running->value);

    $persistedToken = ExecutionTokenModel::query()
        ->where('workflow_instance_id', $persistedInstance->getKey())
        ->firstOrFail();

    expect($persistedToken->status)
        ->toBe(ExecutionTokenStatus::Running->value)
        ->and($persistedToken->attempt_count)
        ->toBe(1);

    // Recover using a new claim after the lease has expired.
    $finalState = $service->recover($instanceId);

    expect($handler->calls)
        ->toBe(2)
        ->and($handler->claimIds[0])
        ->not->toBe($handler->claimIds[1])
        ->and($finalState->instance()->status())
        ->toBe(WorkflowInstanceStatus::Completed)
        // MySQL does not keep JSON object key order, so compare without it.
        ->and($finalState->instance()->executionContext()->data())
        ->toEqual([
            'application_id' => 5001,
            'recovered_result' => true,
        ]);

    $taskExecution = collect($finalState->nodeExecutions())
        ->first(
            fn ($execution): bool => $execution->workflowNodeId()->equals($taskId),
        );

    expect($taskExecution)
        ->not->toBeNull()
        ->and($taskExecution->output())
        ->toBe(['attempt' => 2]);
});

it('cancels a pending workflow and persists its cancellation metadata', function (): void {
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());

    $startId = PublicId::fromString((string) Str::uuid7());
    $endId = PublicId::fromString((string) Str::uuid7());

    $clock = new class implements Clock
    {
        public function now(): DateTimeImmutable
        {
            return new DateTimeImmutable(
                '2026-12-02T10:15:30+05:30',
            );
        }
    };

    app()->instance(Clock::class, $clock);

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode($endId, NodeType::end(), []));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $endId,
        TransitionType::Exclusive,
        [],
    ));

    $repository = app(WorkflowVersionRepository::class);

    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    $service = app(WorkflowExecutionService::class);

    $initialState = $service->start(
        workflowVersionId: $versionId,
        subjectType: 'application',
        subjectId: '5001',
    );

    expect($initialState->instance()->status())
        ->toBe(WorkflowInstanceStatus::Pending)
        ->and($initialState->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Created)
        ->and($initialState->nodeExecutions()[0]->status())
        ->toBe(NodeExecutionStatus::Pending);

    $cancelledState = $service->cancel(
        instanceId: $initialState->instance()->id(),
        cancelledBy: 'user:123',
        reason: 'Application withdrawn by the institution.',
    );

    expect($cancelledState->instance()->status())
        ->toBe(WorkflowInstanceStatus::Cancelled)
        ->and($cancelledState->instance()->cancelledBy())
        ->toBe('user:123')
        ->and($cancelledState->instance()->cancellationReason())
        ->toBe('Application withdrawn by the institution.')
        ->and($cancelledState->instance()->cancelledAt()->getTimestamp())
        ->toBe($clock->now()->getTimestamp())
        ->and($cancelledState->instance()->cancelledAt()->getTimezone()->getName())
        ->toBe('UTC')
        ->and($cancelledState->revision())
        ->toBe(1)
        ->and($cancelledState->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Cancelled)
        ->and($cancelledState->nodeExecutions()[0]->status())
        ->toBe(NodeExecutionStatus::Cancelled);

    $persistedInstance = WorkflowInstanceModel::query()
        ->where('public_id', $initialState->instance()->id()->toString())
        ->firstOrFail();

    expect($persistedInstance->status)
        ->toBe(WorkflowInstanceStatus::Cancelled->value)
        ->and($persistedInstance->cancelled_by)
        ->toBe('user:123')
        ->and($persistedInstance->cancellation_reason)
        ->toBe('Application withdrawn by the institution.');

    expect(NodeExecutionModel::query()
        ->where('workflow_instance_id', $persistedInstance->getKey())
        ->where('status', NodeExecutionStatus::Cancelled->value)
        ->count())->toBe(1);

    expect(ExecutionTokenModel::query()
        ->where('workflow_instance_id', $persistedInstance->getKey())
        ->where('status', ExecutionTokenStatus::Cancelled->value)
        ->count())->toBe(1);
});

it('cancels a running workflow and revokes the active worker lease', function (): void {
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
    $version->addNode(new WorkflowNode($taskId, NodeType::action(), ['action' => 'tests.cancellable']));
    $version->addNode(new WorkflowNode($endId, NodeType::end(), []));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $taskId,
        TransitionType::Exclusive,
        [],
    ));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $taskId,
        $endId,
        TransitionType::Exclusive,
        [],
    ));

    $repository = app(WorkflowVersionRepository::class);

    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    $handler = new class implements ActionHandler
    {
        public mixed $cancelledState = null;

        public mixed $heartbeatException = null;

        public function handle(ExecutionInput $input): ExecutionResult
        {
            $this->cancelledState = app(WorkflowExecutionService::class)->cancel(
                instanceId: $input->workflowInstanceId(),
                cancelledBy: 'user:456',
                reason: 'Application withdrawn during processing.',
            );

            try {
                app(WorkflowExecutionService::class)->heartbeat(
                    instanceId: $input->workflowInstanceId(),
                    tokenId: $input->tokenId(),
                    claimId: $input->claimId(),
                );
            } catch (Throwable $exception) {
                $this->heartbeatException = $exception;
            }

            return ExecutionResult::completed([
                'processed' => true,
            ]);
        }
    };

    app(ActionHandlerRegistry::class)->register(
        'tests.cancellable',
        $handler,
    );

    $service = app(WorkflowExecutionService::class);

    $initialState = $service->start(
        workflowVersionId: $versionId,
        subjectType: 'application',
        subjectId: '5002',
    );

    // The worker must not be able to commit its result after cancellation.
    $workerException = null;

    try {
        $service->run($initialState->instance()->id());
    } catch (Throwable $exception) {
        $workerException = $exception;
    }

    expect($workerException)->toBeInstanceOf(Throwable::class);

    expect($handler->heartbeatException)
        ->toBeInstanceOf(ExecutionTokenOwnershipException::class);

    $cancelledState = $handler->cancelledState;

    expect($cancelledState)->not->toBeNull()
        ->and($cancelledState->instance()->status())
        ->toBe(WorkflowInstanceStatus::Cancelled)
        ->and($cancelledState->instance()->cancelledBy())
        ->toBe('user:456')
        ->and($cancelledState->instance()->cancellationReason())
        ->toBe('Application withdrawn during processing.')
        ->and($cancelledState->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Cancelled)
        ->and($cancelledState->executionTokens()[0]->lease())
        ->toBeNull()
        ->and($cancelledState->nodeExecutions()[1]->status())
        ->toBe(NodeExecutionStatus::Cancelled);

    $persistedInstance = WorkflowInstanceModel::query()
        ->where('public_id', $initialState->instance()->id()->toString())
        ->firstOrFail();

    expect($persistedInstance->status)
        ->toBe(WorkflowInstanceStatus::Cancelled->value);

    expect(ExecutionTokenModel::query()
        ->where('workflow_instance_id', $persistedInstance->getKey())
        ->where('status', ExecutionTokenStatus::Cancelled->value)
        ->count())->toBe(1);

    expect(NodeExecutionModel::query()
        ->where('workflow_instance_id', $persistedInstance->getKey())
        ->where('status', NodeExecutionStatus::Cancelled->value)
        ->count())->toBe(1);
});

it('cancels a waiting workflow while preserving completed node history', function (): void {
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
    $version->addNode(new WorkflowNode($taskId, NodeType::action(), ['action' => 'tests.waiting']));
    $version->addNode(new WorkflowNode($endId, NodeType::end(), []));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $taskId,
        TransitionType::Exclusive,
        [],
    ));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $taskId,
        $endId,
        TransitionType::Exclusive,
        [],
    ));

    $repository = app(WorkflowVersionRepository::class);

    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    $handler = new class implements ActionHandler
    {
        public function handle(ExecutionInput $input): ExecutionResult
        {
            return ExecutionResult::waiting([
                'approval_status' => 'pending',
            ]);
        }
    };

    app(ActionHandlerRegistry::class)->register(
        'tests.waiting',
        $handler,
    );

    $service = app(WorkflowExecutionService::class);

    $initialState = $service->start(
        workflowVersionId: $versionId,
        subjectType: 'application',
        subjectId: '5003',
    );

    $waitingState = $service->run($initialState->instance()->id());

    expect($waitingState->instance()->status())
        ->toBe(WorkflowInstanceStatus::Waiting)
        ->and($waitingState->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Waiting)
        ->and($waitingState->nodeExecutions()[0]->status())
        ->toBe(NodeExecutionStatus::Completed)
        ->and($waitingState->nodeExecutions()[1]->status())
        ->toBe(NodeExecutionStatus::Waiting);

    $cancelledState = $service->cancel(
        instanceId: $initialState->instance()->id(),
        cancelledBy: 'admin:42',
        reason: 'Approval process withdrawn.',
    );

    expect($cancelledState->instance()->status())
        ->toBe(WorkflowInstanceStatus::Cancelled)
        ->and($cancelledState->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Cancelled)
        ->and($cancelledState->executionTokens()[0]->lease())
        ->toBeNull()
        ->and($cancelledState->nodeExecutions()[0]->status())
        ->toBe(NodeExecutionStatus::Completed)
        ->and($cancelledState->nodeExecutions()[1]->status())
        ->toBe(NodeExecutionStatus::Cancelled);

    $persistedInstance = WorkflowInstanceModel::query()
        ->where('public_id', $initialState->instance()->id()->toString())
        ->firstOrFail();

    expect($persistedInstance->status)
        ->toBe(WorkflowInstanceStatus::Cancelled->value);

    expect(NodeExecutionModel::query()
        ->where('workflow_instance_id', $persistedInstance->getKey())
        ->where('status', NodeExecutionStatus::Completed->value)
        ->count())->toBe(1)
        ->and(NodeExecutionModel::query()
            ->where('workflow_instance_id', $persistedInstance->getKey())
            ->where('status', NodeExecutionStatus::Cancelled->value)
            ->count())->toBe(1);
});

it('makes repeated workflow cancellation idempotent', function (): void {
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());

    $startId = PublicId::fromString((string) Str::uuid7());
    $endId = PublicId::fromString((string) Str::uuid7());

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode($endId, NodeType::end(), []));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $endId,
        TransitionType::Exclusive,
        [],
    ));

    $repository = app(WorkflowVersionRepository::class);

    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    $service = app(WorkflowExecutionService::class);

    $initialState = $service->start(
        workflowVersionId: $versionId,
        subjectType: 'application',
        subjectId: '5004',
    );

    $firstCancellation = $service->cancel(
        instanceId: $initialState->instance()->id(),
        cancelledBy: 'user:123',
        reason: 'Original cancellation reason.',
    );

    $originalTimestamp = $firstCancellation->instance()->cancelledAt();

    $secondCancellation = $service->cancel(
        instanceId: $initialState->instance()->id(),
        cancelledBy: 'admin:999',
        reason: 'A different cancellation reason.',
    );

    expect($secondCancellation->instance()->status())
        ->toBe(WorkflowInstanceStatus::Cancelled)
        ->and($secondCancellation->revision())
        ->toBe(1)
        ->and($secondCancellation->instance()->cancelledBy())
        ->toBe('user:123')
        ->and($secondCancellation->instance()->cancellationReason())
        ->toBe('Original cancellation reason.')
        ->and($secondCancellation->instance()->cancelledAt()->getTimestamp())
        ->toBe($originalTimestamp->getTimestamp())
        ->and($secondCancellation->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Cancelled)
        ->and($secondCancellation->nodeExecutions()[0]->status())
        ->toBe(NodeExecutionStatus::Cancelled);

    $persistedInstance = WorkflowInstanceModel::query()
        ->where('public_id', $initialState->instance()->id()->toString())
        ->firstOrFail();

    expect($persistedInstance->cancelled_by)
        ->toBe('user:123')
        ->and($persistedInstance->cancellation_reason)
        ->toBe('Original cancellation reason.');
});

it('rejects cancellation of a completed workflow without changing its state', function (): void {
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());

    $startId = PublicId::fromString((string) Str::uuid7());
    $endId = PublicId::fromString((string) Str::uuid7());

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode($endId, NodeType::end(), []));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $endId,
        TransitionType::Exclusive,
        [],
    ));

    $repository = app(WorkflowVersionRepository::class);

    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    $service = app(WorkflowExecutionService::class);

    $initialState = $service->start(
        workflowVersionId: $versionId,
        subjectType: 'application',
        subjectId: '5005',
    );

    $completedState = $service->run($initialState->instance()->id());

    expect($completedState->instance()->status())
        ->toBe(WorkflowInstanceStatus::Completed);

    expect(fn () => $service->cancel(
        instanceId: $initialState->instance()->id(),
        cancelledBy: 'admin:42',
        reason: 'Attempted cancellation after completion.',
    ))->toThrow(DomainException::class);

    $persistedInstance = WorkflowInstanceModel::query()
        ->where('public_id', $initialState->instance()->id()->toString())
        ->firstOrFail();

    expect($persistedInstance->status)
        ->toBe(WorkflowInstanceStatus::Completed->value)
        ->and($persistedInstance->cancelled_at)
        ->toBeNull()
        ->and($persistedInstance->cancelled_by)
        ->toBeNull()
        ->and($persistedInstance->cancellation_reason)
        ->toBeNull();

    $restoredState = app(
        ExecutionRepository::class
    )->findById($initialState->instance()->id());

    expect($restoredState)->not->toBeNull()
        ->and($restoredState->revision())
        ->toBe($completedState->revision())
        ->and($restoredState->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Completed);
});

it('rejects cancellation of a failed workflow without changing its state', function (): void {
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
    $version->addNode(new WorkflowNode($taskId, NodeType::action(), ['action' => 'tests.failing']));
    $version->addNode(new WorkflowNode($endId, NodeType::end(), []));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $taskId,
        TransitionType::Exclusive,
        [],
    ));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $taskId,
        $endId,
        TransitionType::Exclusive,
        [],
    ));

    $repository = app(WorkflowVersionRepository::class);

    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    $handler = new class implements ActionHandler
    {
        public function handle(ExecutionInput $input): ExecutionResult
        {
            throw new RuntimeException('Simulated failure for cancellation test.');
        }
    };

    app(ActionHandlerRegistry::class)->register(
        'tests.failing',
        $handler,
    );

    $service = app(WorkflowExecutionService::class);

    $initialState = $service->start(
        workflowVersionId: $versionId,
        subjectType: 'application',
        subjectId: '5006',
    );

    expect(fn () => $service->run($initialState->instance()->id()))
        ->toThrow(
            RuntimeException::class,
            'Simulated failure for cancellation test.',
        );

    $failedState = app(
        ExecutionRepository::class
    )->findById($initialState->instance()->id());

    expect($failedState)->not->toBeNull()
        ->and($failedState->instance()->status())
        ->toBe(WorkflowInstanceStatus::Failed);

    expect(fn () => $service->cancel(
        instanceId: $initialState->instance()->id(),
        cancelledBy: 'admin:42',
        reason: 'Attempted cancellation after failure.',
    ))->toThrow(DomainException::class);

    $restoredState = app(
        ExecutionRepository::class
    )->findById($initialState->instance()->id());

    expect($restoredState)->not->toBeNull()
        ->and($restoredState->instance()->status())
        ->toBe(WorkflowInstanceStatus::Failed)
        ->and($restoredState->revision())
        ->toBe($failedState->revision())
        ->and($restoredState->instance()->cancelledAt())
        ->toBeNull()
        ->and($restoredState->instance()->cancelledBy())
        ->toBeNull()
        ->and($restoredState->instance()->cancellationReason())
        ->toBeNull()
        ->and($restoredState->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Failed);
});

it('rejects cancellation with a blank actor or reason without changing the workflow', function (): void {
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());

    $startId = PublicId::fromString((string) Str::uuid7());
    $endId = PublicId::fromString((string) Str::uuid7());

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode($endId, NodeType::end(), []));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $endId,
        TransitionType::Exclusive,
        [],
    ));

    $repository = app(WorkflowVersionRepository::class);

    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    $service = app(WorkflowExecutionService::class);

    $initialState = $service->start(
        workflowVersionId: $versionId,
        subjectType: 'application',
        subjectId: '5007',
    );

    expect(fn () => $service->cancel(
        instanceId: $initialState->instance()->id(),
        cancelledBy: '   ',
        reason: 'Valid cancellation reason.',
    ))->toThrow(DomainException::class, 'A cancellation actor is required.');

    expect(fn () => $service->cancel(
        instanceId: $initialState->instance()->id(),
        cancelledBy: 'user:123',
        reason: '   ',
    ))->toThrow(DomainException::class, 'A cancellation reason is required');

    $restoredState = app(
        ExecutionRepository::class
    )->findById($initialState->instance()->id());

    expect($restoredState)->not->toBeNull()
        ->and($restoredState->instance()->status())
        ->toBe(WorkflowInstanceStatus::Pending)
        ->and($restoredState->revision())
        ->toBe(0)
        ->and($restoredState->instance()->cancelledAt())
        ->toBeNull()
        ->and($restoredState->instance()->cancelledBy())
        ->toBeNull()
        ->and($restoredState->instance()->cancellationReason())
        ->toBeNull();
});

it('validates cancellation metadata on repeated cancellation without changing original metadata', function (): void {
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());

    $startId = PublicId::fromString((string) Str::uuid7());
    $endId = PublicId::fromString((string) Str::uuid7());

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode($endId, NodeType::end(), []));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $endId,
        TransitionType::Exclusive,
        [],
    ));

    $repository = app(WorkflowVersionRepository::class);

    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    $service = app(WorkflowExecutionService::class);

    $initialState = $service->start(
        workflowVersionId: $versionId,
        subjectType: 'application',
        subjectId: '5008',
    );

    $cancelledState = $service->cancel(
        instanceId: $initialState->instance()->id(),
        cancelledBy: 'user:123',
        reason: 'Original cancellation reason.',
    );

    expect(fn () => $service->cancel(
        instanceId: $initialState->instance()->id(),
        cancelledBy: '   ',
        reason: 'Another reason.',
    ))->toThrow(DomainException::class, 'A cancellation actor is required.');

    expect(fn () => $service->cancel(
        instanceId: $initialState->instance()->id(),
        cancelledBy: 'admin:42',
        reason: '   ',
    ))->toThrow(DomainException::class, 'A cancellation reason is required');

    $restoredState = app(
        ExecutionRepository::class
    )->findById($initialState->instance()->id());

    expect($restoredState)->not->toBeNull()
        ->and($restoredState->instance()->status())
        ->toBe(WorkflowInstanceStatus::Cancelled)
        ->and($restoredState->revision())
        ->toBe($cancelledState->revision())
        ->and($restoredState->instance()->cancelledBy())
        ->toBe('user:123')
        ->and($restoredState->instance()->cancellationReason())
        ->toBe('Original cancellation reason.')
        ->and($restoredState->instance()->cancelledAt())
        ->toEqual($cancelledState->instance()->cancelledAt());
});

it('prevents cancelled workflows from resuming or recovering and returns them unchanged from run', function (): void {
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());

    $startId = PublicId::fromString((string) Str::uuid7());
    $endId = PublicId::fromString((string) Str::uuid7());

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode($endId, NodeType::end(), []));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $endId,
        TransitionType::Exclusive,
        [],
    ));

    $repository = app(WorkflowVersionRepository::class);

    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    $service = app(WorkflowExecutionService::class);

    $initialState = $service->start(
        workflowVersionId: $versionId,
        subjectType: 'application',
        subjectId: '5009',
    );

    $cancelledState = $service->cancel(
        instanceId: $initialState->instance()->id(),
        cancelledBy: 'user:123',
        reason: 'Application withdrawn.',
    );

    expect($cancelledState->instance()->status())
        ->toBe(WorkflowInstanceStatus::Cancelled);

    // run() must return the terminal state without executing anything.
    $runState = $service->run($initialState->instance()->id());

    expect($runState->instance()->status())
        ->toBe(WorkflowInstanceStatus::Cancelled)
        ->and($runState->revision())
        ->toBe($cancelledState->revision());

    // A cancelled workflow cannot be resumed.
    expect(fn () => $service->resume($initialState->instance()->id()))
        ->toThrow(
            LogicException::class,
            'Only a waiting workflow execution can be resumed.',
        );

    // A cancelled workflow cannot be recovered.
    expect(fn () => $service->recover($initialState->instance()->id()))
        ->toThrow(
            LogicException::class,
            'Only a running workflow execution can be recovered.',
        );

    $restoredState = app(
        ExecutionRepository::class
    )->findById($initialState->instance()->id());

    expect($restoredState)->not->toBeNull()
        ->and($restoredState->instance()->status())
        ->toBe(WorkflowInstanceStatus::Cancelled)
        ->and($restoredState->revision())
        ->toBe($cancelledState->revision())
        ->and($restoredState->instance()->cancelledBy())
        ->toBe('user:123')
        ->and($restoredState->instance()->cancellationReason())
        ->toBe('Application withdrawn.');
});

it('rolls back all cancellation changes when token persistence fails', function (): void {
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());

    $startId = PublicId::fromString((string) Str::uuid7());
    $endId = PublicId::fromString((string) Str::uuid7());

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode($endId, NodeType::end(), []));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $endId,
        TransitionType::Exclusive,
        [],
    ));

    $repository = app(WorkflowVersionRepository::class);

    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    $service = app(WorkflowExecutionService::class);

    $initialState = $service->start(
        workflowVersionId: $versionId,
        subjectType: 'application',
        subjectId: '5010',
    );

    $eventName = 'eloquent.updating: '.ExecutionTokenModel::class;

    // Inject a failure when the repository tries to persist
    // the cancelled execution token.
    Event::listen(
        $eventName,
        static function (ExecutionTokenModel $token): void {
            if ($token->status === ExecutionTokenStatus::Cancelled->value) {
                throw new RuntimeException(
                    'Simulated token persistence failure.',
                );
            }
        },
    );

    try {
        expect(fn () => $service->cancel(
            instanceId: $initialState->instance()->id(),
            cancelledBy: 'user:123',
            reason: 'Testing transaction rollback.',
        ))->toThrow(
            RuntimeException::class,
            'Simulated token persistence failure.',
        );
    } finally {
        Event::forget($eventName);
    }

    // Reload the state from the database, not from the mutated
    // in-memory objects used during the failed cancellation.
    $restoredState = app(
        ExecutionRepository::class
    )->findById($initialState->instance()->id());

    expect($restoredState)->not->toBeNull()
        ->and($restoredState->instance()->status())
        ->toBe(WorkflowInstanceStatus::Pending)
        ->and($restoredState->revision())
        ->toBe(0)
        ->and($restoredState->instance()->cancelledAt())
        ->toBeNull()
        ->and($restoredState->instance()->cancelledBy())
        ->toBeNull()
        ->and($restoredState->instance()->cancellationReason())
        ->toBeNull()
        ->and($restoredState->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Created)
        ->and($restoredState->nodeExecutions()[0]->status())
        ->toBe(NodeExecutionStatus::Pending);

    $persistedInstance = WorkflowInstanceModel::query()
        ->where('public_id', $initialState->instance()->id()->toString())
        ->firstOrFail();

    expect($persistedInstance->status)
        ->toBe(WorkflowInstanceStatus::Pending->value)
        ->and($persistedInstance->execution_revision)
        ->toBe(0)
        ->and($persistedInstance->cancelled_at)
        ->toBeNull()
        ->and($persistedInstance->cancelled_by)
        ->toBeNull()
        ->and($persistedInstance->cancellation_reason)
        ->toBeNull();

    expect(NodeExecutionModel::query()
        ->where('workflow_instance_id', $persistedInstance->getKey())
        ->where('status', NodeExecutionStatus::Pending->value)
        ->count())->toBe(1);

    expect(ExecutionTokenModel::query()
        ->where('workflow_instance_id', $persistedInstance->getKey())
        ->where('status', ExecutionTokenStatus::Created->value)
        ->count())->toBe(1);
});

/**
 * Publish a workflow whose human tasks run in sequence. Each task can be
 * approved (go to the next task, or to the approved end after the last one)
 * or rejected (go to the rejected end).
 *
 * @param  list<string>  $taskLabels
 * @return array{versionId: PublicId, approvedEndId: PublicId, rejectedEndId: PublicId, taskIds: list<PublicId>}
 */
function publishHumanTaskWorkflow(array $taskLabels = ['Junior clerk review']): array
{
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());
    $startId = PublicId::fromString((string) Str::uuid7());
    $approvedEndId = PublicId::fromString((string) Str::uuid7());
    $rejectedEndId = PublicId::fromString((string) Str::uuid7());

    $taskIds = array_map(
        fn (): PublicId => PublicId::fromString((string) Str::uuid7()),
        $taskLabels,
    );

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode($approvedEndId, NodeType::end(), []));
    $version->addNode(new WorkflowNode($rejectedEndId, NodeType::end(), []));

    foreach ($taskLabels as $index => $label) {
        $version->addNode(new WorkflowNode($taskIds[$index], NodeType::humanTask(), [
            'label' => $label,
            'outcomes' => ['approved', 'rejected'],
            'assignees' => [['type' => 'role', 'id' => 'reviewers']],
        ]));
    }

    $addTransition = function (PublicId $source, PublicId $target, array $configuration) use ($version): void {
        $version->addTransition(new WorkflowTransition(
            PublicId::fromString((string) Str::uuid7()),
            $source,
            $target,
            TransitionType::Exclusive,
            $configuration,
        ));
    };

    $addTransition($startId, $taskIds[0], []);

    foreach ($taskIds as $index => $taskId) {
        $addTransition($taskId, $taskIds[$index + 1] ?? $approvedEndId, ['outcome' => 'approved']);
        $addTransition($taskId, $rejectedEndId, ['outcome' => 'rejected']);
    }

    $repository = app(WorkflowVersionRepository::class);

    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    return [
        'versionId' => $versionId,
        'approvedEndId' => $approvedEndId,
        'rejectedEndId' => $rejectedEndId,
        'taskIds' => $taskIds,
    ];
}

function startHumanTaskWorkflow(PublicId $versionId): PublicId
{
    $service = app(WorkflowExecutionService::class);

    $state = $service->start(
        workflowVersionId: $versionId,
        subjectType: 'application',
        subjectId: '7001',
    );

    $service->run($state->instance()->id());

    return $state->instance()->id();
}

it('waits at a human task without claiming the token', function (): void {
    $workflow = publishHumanTaskWorkflow();

    $state = app(ExecutionRepository::class)->findById(
        startHumanTaskWorkflow($workflow['versionId']),
    );

    expect($state->instance()->status())
        ->toBe(WorkflowInstanceStatus::Waiting)
        ->and($state->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Waiting)
        ->and($state->executionTokens()[0]->lease())
        ->toBeNull()
        ->and($state->nodeExecutions())
        ->toHaveCount(2)
        ->and($state->nodeExecutions()[1]->status())
        ->toBe(NodeExecutionStatus::Waiting);
});

it('follows the approved transition and records the decision', function (): void {
    $workflow = publishHumanTaskWorkflow();
    $instanceId = startHumanTaskWorkflow($workflow['versionId']);

    $state = app(WorkflowExecutionService::class)->completeHumanTask(
        workflowInstanceId: $instanceId,
        outcome: 'approved',
        completedBy: 'user:42',
    );

    expect($state->instance()->status())
        ->toBe(WorkflowInstanceStatus::Completed)
        ->and($state->nodeExecutions())
        ->toHaveCount(3)
        ->and($state->nodeExecutions()[1]->status())
        ->toBe(NodeExecutionStatus::Completed)
        // MySQL does not keep JSON object key order, so compare without it.
        ->and($state->nodeExecutions()[1]->output())
        ->toEqual(['outcome' => 'approved', 'completed_by' => 'user:42'])
        ->and($state->nodeExecutions()[2]->workflowNodeId()->equals($workflow['approvedEndId']))
        ->toBeTrue();
});

it('follows the rejected transition to its own end node', function (): void {
    $workflow = publishHumanTaskWorkflow();
    $instanceId = startHumanTaskWorkflow($workflow['versionId']);

    $state = app(WorkflowExecutionService::class)->completeHumanTask(
        workflowInstanceId: $instanceId,
        outcome: 'rejected',
        completedBy: 'user:42',
    );

    expect($state->instance()->status())
        ->toBe(WorkflowInstanceStatus::Completed)
        ->and($state->nodeExecutions()[2]->workflowNodeId()->equals($workflow['rejectedEndId']))
        ->toBeTrue();
});

it('waits at the next human task after an approval', function (): void {
    $workflow = publishHumanTaskWorkflow(['Junior clerk review', 'Director approval']);
    $instanceId = startHumanTaskWorkflow($workflow['versionId']);
    $service = app(WorkflowExecutionService::class);

    $state = $service->completeHumanTask($instanceId, 'approved', 'clerk:1');

    expect($state->instance()->status())
        ->toBe(WorkflowInstanceStatus::Waiting)
        ->and($state->executionTokens()[0]->currentWorkflowNodeId()->equals($workflow['taskIds'][1]))
        ->toBeTrue();

    $state = $service->completeHumanTask($instanceId, 'approved', 'director:1');

    expect($state->instance()->status())
        ->toBe(WorkflowInstanceStatus::Completed)
        ->and($state->nodeExecutions())
        ->toHaveCount(4);
});

it('rejects an outcome the human task does not allow without changing the workflow', function (): void {
    $workflow = publishHumanTaskWorkflow();
    $instanceId = startHumanTaskWorkflow($workflow['versionId']);

    expect(fn () => app(WorkflowExecutionService::class)->completeHumanTask($instanceId, 'escalated', 'user:42'))
        ->toThrow(InvalidHumanTaskOutcome::class);

    $state = app(ExecutionRepository::class)->findById($instanceId);

    expect($state->instance()->status())
        ->toBe(WorkflowInstanceStatus::Waiting)
        ->and($state->nodeExecutions()[1]->status())
        ->toBe(NodeExecutionStatus::Waiting);
});

it('rejects completion when the workflow is not waiting at a human task', function (): void {
    $workflow = publishHumanTaskWorkflow();

    $state = app(WorkflowExecutionService::class)->start(
        workflowVersionId: $workflow['versionId'],
        subjectType: 'application',
        subjectId: '7002',
    );

    expect(fn () => app(WorkflowExecutionService::class)->completeHumanTask($state->instance()->id(), 'approved', 'user:42'))
        ->toThrow(HumanTaskNotWaiting::class);
});

it('rejects a human task completion without an actor', function (): void {
    $workflow = publishHumanTaskWorkflow();
    $instanceId = startHumanTaskWorkflow($workflow['versionId']);

    expect(fn () => app(WorkflowExecutionService::class)->completeHumanTask($instanceId, 'approved', '  '))
        ->toThrow(InvalidArgumentException::class);
});

it('does not resume a waiting human task without a decision', function (): void {
    $workflow = publishHumanTaskWorkflow();
    $instanceId = startHumanTaskWorkflow($workflow['versionId']);

    expect(fn () => app(WorkflowExecutionService::class)->resume($instanceId))
        ->toThrow(LogicException::class, 'Exactly one action must be waiting to resume; a waiting human task must be completed with completeHumanTask().');
});

it('does not recover a workflow waiting at a human task', function (): void {
    $workflow = publishHumanTaskWorkflow();
    $instanceId = startHumanTaskWorkflow($workflow['versionId']);

    expect(fn () => app(WorkflowExecutionService::class)->recover($instanceId))
        ->toThrow(LogicException::class, 'Only a running workflow execution can be recovered.');
});

/**
 * Start -> risk assessment action -> high-risk end (condition) or standard end (fallback).
 *
 * @return array{versionId: PublicId, highRiskEndId: PublicId, standardEndId: PublicId}
 */
function publishConditionalRoutingWorkflow(): array
{
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());
    $startId = PublicId::fromString((string) Str::uuid7());
    $assessId = PublicId::fromString((string) Str::uuid7());
    $highRiskEndId = PublicId::fromString((string) Str::uuid7());
    $standardEndId = PublicId::fromString((string) Str::uuid7());

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode($assessId, NodeType::action(), ['action' => 'tests.assess_risk']));
    $version->addNode(new WorkflowNode($highRiskEndId, NodeType::end(), []));
    $version->addNode(new WorkflowNode($standardEndId, NodeType::end(), []));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $startId,
        $assessId,
        TransitionType::Exclusive,
        [],
    ));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $assessId,
        $highRiskEndId,
        TransitionType::Exclusive,
        ['condition' => ['field' => 'risk', 'operator' => 'equals', 'value' => 'high']],
    ));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $assessId,
        $standardEndId,
        TransitionType::Fallback,
        [],
    ));

    $repository = app(WorkflowVersionRepository::class);

    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    // The action writes the risk level into the context that the condition reads.
    app(ActionHandlerRegistry::class)->register('tests.assess_risk', new class implements ActionHandler
    {
        public function handle(ExecutionInput $input): ExecutionResult
        {
            $context = $input->context()->data();
            $cost = $context['project']['cost'] ?? 0;

            return ExecutionResult::completed(
                contextData: $context + ['risk' => $cost > 5000000 ? 'high' : 'standard'],
            );
        }
    });

    return [
        'versionId' => $versionId,
        'highRiskEndId' => $highRiskEndId,
        'standardEndId' => $standardEndId,
    ];
}

it('routes by a condition on context data written by an action', function (int $cost, string $expectedEnd): void {
    $workflow = publishConditionalRoutingWorkflow();
    $service = app(WorkflowExecutionService::class);

    $state = $service->start(
        workflowVersionId: $workflow['versionId'],
        subjectType: 'application',
        subjectId: '8001',
        context: ['project' => ['cost' => $cost]],
    );

    $state = $service->run($state->instance()->id());

    expect($state->instance()->status())
        ->toBe(WorkflowInstanceStatus::Completed)
        ->and($state->nodeExecutions()[2]->workflowNodeId()->equals($workflow[$expectedEnd]))
        ->toBeTrue();
})->with([
    'high cost follows the condition' => [6000000, 'highRiskEndId'],
    'low cost follows the fallback' => [100000, 'standardEndId'],
]);

it('returns a human task for clarification without following a transition', function (): void {
    $workflow = publishHumanTaskWorkflow();
    $instanceId = startHumanTaskWorkflow($workflow['versionId']);

    $state = app(WorkflowExecutionService::class)->returnForClarification(
        workflowInstanceId: $instanceId,
        returnedBy: 'clerk:1',
        reason: 'The site plan is missing.',
    );

    $returnedTask = $state->nodeExecutions()[1];

    expect($state->instance()->status())
        ->toBe(WorkflowInstanceStatus::Returned)
        ->and($state->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Waiting)
        ->and($state->executionTokens()[0]->currentWorkflowNodeId()->equals($workflow['taskIds'][0]))
        ->toBeTrue()
        ->and($state->nodeExecutions())
        ->toHaveCount(2)
        ->and($returnedTask->status())
        ->toBe(NodeExecutionStatus::Returned)
        ->and($returnedTask->output()['returned_by'])
        ->toBe('clerk:1')
        ->and($returnedTask->output()['reason'])
        ->toBe('The site plan is missing.')
        ->and($returnedTask->output())
        ->toHaveKey('returned_at');
});

it('enters the human task again after resubmission and keeps the history', function (): void {
    $workflow = publishHumanTaskWorkflow();
    $instanceId = startHumanTaskWorkflow($workflow['versionId']);
    $service = app(WorkflowExecutionService::class);

    $service->returnForClarification($instanceId, 'clerk:1', 'The site plan is missing.');

    $state = $service->resubmit($instanceId, 'applicant:7');

    expect($state->instance()->status())
        ->toBe(WorkflowInstanceStatus::Waiting)
        ->and($state->nodeExecutions())
        ->toHaveCount(3)
        ->and($state->nodeExecutions()[1]->status())
        ->toBe(NodeExecutionStatus::Returned)
        ->and($state->nodeExecutions()[2]->status())
        ->toBe(NodeExecutionStatus::Waiting)
        ->and($state->nodeExecutions()[2]->workflowNodeId()->equals($workflow['taskIds'][0]))
        ->toBeTrue();

    $state = $service->completeHumanTask($instanceId, 'approved', 'clerk:1');

    $decidedTask = $state->nodeExecutions()[2];

    expect($state->instance()->status())
        ->toBe(WorkflowInstanceStatus::Completed)
        ->and($decidedTask->output()['outcome'])
        ->toBe('approved')
        ->and($decidedTask->output()['resubmitted_by'])
        ->toBe('applicant:7')
        ->and($decidedTask->output())
        ->toHaveKey('resubmitted_at');
});

it('supports returning a human task more than once', function (): void {
    $workflow = publishHumanTaskWorkflow();
    $instanceId = startHumanTaskWorkflow($workflow['versionId']);
    $service = app(WorkflowExecutionService::class);

    $service->returnForClarification($instanceId, 'clerk:1', 'The site plan is missing.');
    $service->resubmit($instanceId, 'applicant:7');
    $service->returnForClarification($instanceId, 'clerk:1', 'The site plan is unsigned.');
    $state = $service->resubmit($instanceId, 'applicant:7');

    $statuses = array_map(
        fn ($execution) => $execution->status(),
        $state->nodeExecutions(),
    );

    expect($statuses)->toBe([
        NodeExecutionStatus::Completed,
        NodeExecutionStatus::Returned,
        NodeExecutionStatus::Returned,
        NodeExecutionStatus::Waiting,
    ]);
});

it('returns only a workflow that is waiting at a human task', function (): void {
    $workflow = publishHumanTaskWorkflow();

    $state = app(WorkflowExecutionService::class)->start(
        workflowVersionId: $workflow['versionId'],
        subjectType: 'application',
        subjectId: '9001',
    );

    expect(fn () => app(WorkflowExecutionService::class)->returnForClarification($state->instance()->id(), 'clerk:1', 'Missing plan.'))
        ->toThrow(HumanTaskNotWaiting::class);
});

it('resubmits only a returned workflow', function (): void {
    $workflow = publishHumanTaskWorkflow();
    $instanceId = startHumanTaskWorkflow($workflow['versionId']);

    expect(fn () => app(WorkflowExecutionService::class)->resubmit($instanceId, 'applicant:7'))
        ->toThrow(WorkflowNotReturned::class);
});

it('rejects a return or resubmission without an actor or reason', function (Closure $call): void {
    $workflow = publishHumanTaskWorkflow();
    $instanceId = startHumanTaskWorkflow($workflow['versionId']);

    expect(fn () => $call(app(WorkflowExecutionService::class), $instanceId))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'blank return actor' => [fn (WorkflowExecutionService $service, PublicId $id) => $service->returnForClarification($id, ' ', 'Missing plan.')],
    'blank return reason' => [fn (WorkflowExecutionService $service, PublicId $id) => $service->returnForClarification($id, 'clerk:1', ' ')],
    'blank resubmission actor' => [fn (WorkflowExecutionService $service, PublicId $id) => $service->resubmit($id, ' ')],
]);

it('refuses other operations while a workflow is returned', function (Closure $call, string $exception): void {
    $workflow = publishHumanTaskWorkflow();
    $instanceId = startHumanTaskWorkflow($workflow['versionId']);
    $service = app(WorkflowExecutionService::class);

    $service->returnForClarification($instanceId, 'clerk:1', 'The site plan is missing.');

    expect(fn () => $call($service, $instanceId))->toThrow($exception);

    expect(app(ExecutionRepository::class)->findById($instanceId)->instance()->status())
        ->toBe(WorkflowInstanceStatus::Returned);
})->with([
    'complete' => [fn (WorkflowExecutionService $service, PublicId $id) => $service->completeHumanTask($id, 'approved', 'clerk:1'), HumanTaskNotWaiting::class],
    'return again' => [fn (WorkflowExecutionService $service, PublicId $id) => $service->returnForClarification($id, 'clerk:1', 'Again.'), HumanTaskNotWaiting::class],
    'resume' => [fn (WorkflowExecutionService $service, PublicId $id) => $service->resume($id), LogicException::class],
    'run' => [fn (WorkflowExecutionService $service, PublicId $id) => $service->run($id), LogicException::class],
    'recover' => [fn (WorkflowExecutionService $service, PublicId $id) => $service->recover($id), LogicException::class],
]);

it('cancels a returned workflow', function (): void {
    $workflow = publishHumanTaskWorkflow();
    $instanceId = startHumanTaskWorkflow($workflow['versionId']);
    $service = app(WorkflowExecutionService::class);

    $service->returnForClarification($instanceId, 'clerk:1', 'The site plan is missing.');

    $state = $service->cancel($instanceId, 'admin:1', 'Applicant withdrew.');

    expect($state->instance()->status())
        ->toBe(WorkflowInstanceStatus::Cancelled)
        ->and($state->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Cancelled)
        ->and($state->nodeExecutions()[1]->status())
        ->toBe(NodeExecutionStatus::Returned);
});

/**
 * Publish a chain of human tasks. Each task is "approved" to the next task
 * (or the end); each loop adds an outcome that sends work back.
 *
 * @param  list<array{from: int, to: int, outcome: string, max: int}>  $loops
 * @return array{versionId: PublicId, taskIds: list<PublicId>, loopIds: list<PublicId>}
 */
function publishReviewChain(int $taskCount, array $loops): array
{
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());
    $startId = PublicId::fromString((string) Str::uuid7());
    $endId = PublicId::fromString((string) Str::uuid7());
    $taskIds = [];

    for ($index = 0; $index < $taskCount; $index++) {
        $taskIds[] = PublicId::fromString((string) Str::uuid7());
    }

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);
    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode($endId, NodeType::end(), []));

    foreach ($taskIds as $index => $taskId) {
        $loopOutcomes = array_column(array_filter($loops, fn (array $loop): bool => $loop['from'] === $index), 'outcome');

        $version->addNode(new WorkflowNode($taskId, NodeType::humanTask(), [
            'outcomes' => ['approved', ...$loopOutcomes],
            'assignees' => [['type' => 'role', 'id' => 'reviewers']],
        ]));
    }

    $addTransition = function (PublicId $source, PublicId $target, array $configuration) use ($version): PublicId {
        $id = PublicId::fromString((string) Str::uuid7());

        $version->addTransition(new WorkflowTransition($id, $source, $target, TransitionType::Exclusive, $configuration));

        return $id;
    };

    $addTransition($startId, $taskIds[0], []);

    foreach ($taskIds as $index => $taskId) {
        $addTransition($taskId, $taskIds[$index + 1] ?? $endId, ['outcome' => 'approved']);
    }

    $loopIds = array_map(
        fn (array $loop): PublicId => $addTransition($taskIds[$loop['from']], $taskIds[$loop['to']], [
            'outcome' => $loop['outcome'],
            'max_iterations' => $loop['max'],
        ]),
        $loops,
    );

    $repository = app(WorkflowVersionRepository::class);
    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    return ['versionId' => $versionId, 'taskIds' => $taskIds, 'loopIds' => $loopIds];
}

it('follows a loop exactly as many times as it is configured to', function (int $maxIterations): void {
    $workflow = publishReviewChain(2, [['from' => 1, 'to' => 0, 'outcome' => 'send_back', 'max' => $maxIterations]]);
    $instanceId = startHumanTaskWorkflow($workflow['versionId']);
    $service = app(WorkflowExecutionService::class);

    $service->completeHumanTask($instanceId, 'approved', 'clerk:1');

    for ($iteration = 1; $iteration <= $maxIterations; $iteration++) {
        $state = $service->completeHumanTask($instanceId, 'send_back', 'director:1');

        expect($state->executionTokens()[0]->currentWorkflowNodeId()->equals($workflow['taskIds'][0]))->toBeTrue();

        $service->completeHumanTask($instanceId, 'approved', 'clerk:1');
    }

    expect(fn () => $service->completeHumanTask($instanceId, 'send_back', 'director:1'))
        ->toThrow(LoopLimitReached::class);

    $state = app(ExecutionRepository::class)->findById($instanceId);

    $loopEntries = array_filter(
        $state->nodeExecutions(),
        fn ($execution): bool => $execution->enteredViaTransitionId()?->equals($workflow['loopIds'][0]) === true,
    );

    expect($state->instance()->status())->toBe(WorkflowInstanceStatus::Waiting)
        ->and($state->executionTokens()[0]->currentWorkflowNodeId()->equals($workflow['taskIds'][1]))->toBeTrue()
        ->and($loopEntries)->toHaveCount($maxIterations);

    $state = $service->completeHumanTask($instanceId, 'approved', 'director:1');

    expect($state->instance()->status())->toBe(WorkflowInstanceStatus::Completed);
})->with([
    'limit of 2' => [2],
    'limit of 3' => [3],
]);

it('counts nested loops separately', function (): void {
    $workflow = publishReviewChain(3, [
        ['from' => 2, 'to' => 1, 'outcome' => 'back_to_second', 'max' => 1],
        ['from' => 2, 'to' => 0, 'outcome' => 'back_to_first', 'max' => 1],
    ]);
    $instanceId = startHumanTaskWorkflow($workflow['versionId']);
    $service = app(WorkflowExecutionService::class);

    $service->completeHumanTask($instanceId, 'approved', 'user:1');
    $service->completeHumanTask($instanceId, 'approved', 'user:2');

    // The outer loop re-enters the second task on its normal path ...
    $service->completeHumanTask($instanceId, 'back_to_first', 'user:3');
    $service->completeHumanTask($instanceId, 'approved', 'user:1');
    $service->completeHumanTask($instanceId, 'approved', 'user:2');

    // ... which must not use up the inner loop's single iteration.
    $state = $service->completeHumanTask($instanceId, 'back_to_second', 'user:3');

    expect($state->executionTokens()[0]->currentWorkflowNodeId()->equals($workflow['taskIds'][1]))->toBeTrue();
});

it('fails the workflow when a conditional loop reaches its limit', function (): void {
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());
    $startId = PublicId::fromString((string) Str::uuid7());
    $verifyId = PublicId::fromString((string) Str::uuid7());
    $endId = PublicId::fromString((string) Str::uuid7());

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);
    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode($verifyId, NodeType::action(), ['action' => 'tests.verify_documents']));
    $version->addNode(new WorkflowNode($endId, NodeType::end(), []));

    $version->addTransition(new WorkflowTransition(PublicId::fromString((string) Str::uuid7()), $startId, $verifyId, TransitionType::Exclusive, []));
    $version->addTransition(new WorkflowTransition(PublicId::fromString((string) Str::uuid7()), $verifyId, $verifyId, TransitionType::Exclusive, [
        'condition' => ['field' => 'documents_verified', 'operator' => 'equals', 'value' => false],
        'max_iterations' => 2,
    ]));
    $version->addTransition(new WorkflowTransition(PublicId::fromString((string) Str::uuid7()), $verifyId, $endId, TransitionType::Fallback, []));

    $repository = app(WorkflowVersionRepository::class);
    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    // Verification never succeeds, so the loop keeps being chosen.
    app(ActionHandlerRegistry::class)->register('tests.verify_documents', new class implements ActionHandler
    {
        public function handle(ExecutionInput $input): ExecutionResult
        {
            return ExecutionResult::completed(contextData: ['documents_verified' => false]);
        }
    });

    $service = app(WorkflowExecutionService::class);
    $state = $service->start($versionId, 'application', '9101');

    expect(fn () => $service->run($state->instance()->id()))
        ->toThrow(LogicException::class, 'The workflow loop transition has reached its iteration limit.');

    $state = app(ExecutionRepository::class)->findById($state->instance()->id());

    $verifications = array_filter(
        $state->nodeExecutions(),
        fn ($execution): bool => $execution->workflowNodeId()->equals($verifyId),
    );

    expect($state->instance()->status())->toBe(WorkflowInstanceStatus::Failed)
        ->and($verifications)->toHaveCount(3);
});

/**
 * @return list<WorkflowHistoryModel>
 */
function historyOf(PublicId $instanceId): array
{
    $instance = WorkflowInstanceModel::query()->where('public_id', $instanceId->toString())->sole();

    return WorkflowHistoryModel::query()
        ->where('workflow_instance_id', $instance->id)
        ->orderBy('id')
        ->get()
        ->all();
}

it('records the full lifecycle of a workflow in history and the outbox', function (): void {
    $workflow = publishHumanTaskWorkflow();
    $instanceId = startHumanTaskWorkflow($workflow['versionId']);

    app(WorkflowExecutionService::class)->completeHumanTask($instanceId, 'approved', 'clerk:1');

    $history = historyOf($instanceId);

    // Assignment events are covered by their own tests.
    $lifecycle = array_values(array_filter(
        $history,
        fn (WorkflowHistoryModel $event): bool => $event->event_type !== 'human_task.assigned',
    ));

    expect(array_map(fn (WorkflowHistoryModel $event): string => $event->event_type, $lifecycle))->toBe([
        'workflow.started',
        'transition.followed',
        'human_task.waiting',
        'human_task.completed',
        'transition.followed',
        'workflow.completed',
    ])
        ->and($lifecycle[0]->data)->toMatchArray(['subject_type' => 'application', 'subject_id' => '7001'])
        ->and($lifecycle[3]->actor)->toBe('clerk:1')
        ->and($lifecycle[3]->data)->toBe(['outcome' => 'approved'])
        ->and($lifecycle[4]->data['to_node_id'])->toBe($workflow['approvedEndId']->toString())
        ->and(OutboxMessageModel::query()->orderBy('id')->pluck('public_id')->all())
        ->toBe(array_map(fn (WorkflowHistoryModel $event): string => $event->public_id, $history));
});

it('records the conditions evaluated to choose a transition', function (): void {
    $workflow = publishConditionalRoutingWorkflow();
    $service = app(WorkflowExecutionService::class);

    $state = $service->start(
        workflowVersionId: $workflow['versionId'],
        subjectType: 'application',
        subjectId: '8002',
        context: ['project' => ['cost' => 100000]],
    );

    $service->run($state->instance()->id());

    $routing = array_values(array_filter(
        historyOf($state->instance()->id()),
        fn (WorkflowHistoryModel $event): bool => $event->event_type === 'transition.followed'
            && $event->data['evaluated_conditions'] !== [],
    ));

    expect($routing)->toHaveCount(1)
        ->and(array_values($routing[0]->data['evaluated_conditions']))->toBe([false])
        ->and($routing[0]->data['to_node_id'])->toBe($workflow['standardEndId']->toString());
});

it('records each return and resubmission', function (): void {
    $workflow = publishHumanTaskWorkflow();
    $instanceId = startHumanTaskWorkflow($workflow['versionId']);
    $service = app(WorkflowExecutionService::class);

    $service->returnForClarification($instanceId, 'clerk:1', 'The site plan is missing.');
    $state = $service->resubmit($instanceId, 'applicant:9');

    $events = array_values(array_filter(
        historyOf($instanceId),
        fn (WorkflowHistoryModel $event): bool => str_starts_with($event->event_type, 'human_task.re'),
    ));

    $resubmittedExecution = NodeExecutionModel::query()
        ->where('public_id', $state->nodeExecutions()[2]->id()->toString())
        ->sole();

    expect($events)->toHaveCount(2)
        ->and($events[0]->event_type)->toBe('human_task.returned')
        ->and($events[0]->actor)->toBe('clerk:1')
        ->and($events[0]->data)->toBe(['reason' => 'The site plan is missing.'])
        ->and($events[1]->event_type)->toBe('human_task.resubmitted')
        ->and($events[1]->actor)->toBe('applicant:9')
        ->and($events[1]->node_execution_id)->toBe($resubmittedExecution->id);
});

it('records a cancellation with its actor and reason', function (): void {
    $workflow = publishHumanTaskWorkflow();
    $instanceId = startHumanTaskWorkflow($workflow['versionId']);

    app(WorkflowExecutionService::class)->cancel($instanceId, 'admin:1', 'Duplicate application.');

    $last = array_last(historyOf($instanceId));

    expect($last->event_type)->toBe('workflow.cancelled')
        ->and($last->actor)->toBe('admin:1')
        ->and($last->data)->toBe(['reason' => 'Duplicate application.']);
});

it('records a failed action with its exception class but not its message', function (): void {
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());
    $startId = PublicId::fromString((string) Str::uuid7());
    $actionId = PublicId::fromString((string) Str::uuid7());
    $endId = PublicId::fromString((string) Str::uuid7());

    WorkflowDefinitionModel::query()->create([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);
    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode($actionId, NodeType::action(), ['action' => 'tests.check_passport']));
    $version->addNode(new WorkflowNode($endId, NodeType::end(), []));
    $version->addTransition(new WorkflowTransition(PublicId::fromString((string) Str::uuid7()), $startId, $actionId, TransitionType::Exclusive, []));
    $version->addTransition(new WorkflowTransition(PublicId::fromString((string) Str::uuid7()), $actionId, $endId, TransitionType::Exclusive, []));

    $repository = app(WorkflowVersionRepository::class);
    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    app(ActionHandlerRegistry::class)->register('tests.check_passport', new class implements ActionHandler
    {
        public function handle(ExecutionInput $input): ExecutionResult
        {
            throw new RuntimeException('Applicant passport number P1234567');
        }
    });

    $service = app(WorkflowExecutionService::class);
    $state = $service->start($versionId, 'application', '8003');

    expect(fn () => $service->run($state->instance()->id()))->toThrow(RuntimeException::class);

    $last = array_last(historyOf($state->instance()->id()));
    $outbox = OutboxMessageModel::query()->orderByDesc('id')->first();

    expect($last->event_type)->toBe('workflow.failed')
        // MySQL does not keep JSON object key order, so compare without it.
        ->and($last->data)->toEqual([
            'reason' => 'The action handler failed.',
            'exception' => RuntimeException::class,
        ])
        ->and(json_encode($last->data))->not->toContain('P1234567')
        ->and(json_encode($outbox?->payload))->not->toContain('P1234567');
});

/**
 * Publish start -> one human task -> end, with the given task configuration,
 * and start it so the task is waiting.
 *
 * @param  array<string, mixed>  $taskConfiguration
 * @return array{instanceId: PublicId, taskId: PublicId}
 */
function startAssignedTask(array $taskConfiguration): array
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
    $version->addNode(new WorkflowNode($taskId, NodeType::humanTask(), ['outcomes' => ['approved']] + $taskConfiguration));
    $version->addNode(new WorkflowNode($endId, NodeType::end(), []));
    $version->addTransition(new WorkflowTransition(PublicId::fromString((string) Str::uuid7()), $startId, $taskId, TransitionType::Exclusive, []));
    $version->addTransition(new WorkflowTransition(PublicId::fromString((string) Str::uuid7()), $taskId, $endId, TransitionType::Exclusive, ['outcome' => 'approved']));

    $repository = app(WorkflowVersionRepository::class);
    $version = $repository->save($version);
    $version->publish((new GraphValidator)->validate($version));
    $repository->save($version);

    return ['instanceId' => startHumanTaskWorkflow($versionId), 'taskId' => $taskId];
}

/**
 * @return array<string, string> Assignee => status, for the latest task execution.
 */
function assignmentsOf(PublicId $instanceId): array
{
    $state = app(ExecutionRepository::class)->findById($instanceId);
    $latest = array_last($state->nodeExecutions());
    $statuses = [];

    foreach ($state->taskAssignments() as $assignment) {
        if ($assignment->nodeExecutionId()->equals($latest->id())) {
            $statuses[$assignment->assignee()] = $assignment->status()->value;
        }
    }

    return $statuses;
}

it('assigns a human task to the resolved actors when it becomes active', function (): void {
    $task = startAssignedTask(['assignees' => [
        ['type' => 'user', 'id' => 'clerk:1'],
        ['type' => 'user', 'id' => 'director:1'],
        ['type' => 'user', 'id' => 'clerk:1'],
    ]]);

    $state = app(ExecutionRepository::class)->findById($task['instanceId']);
    $assigned = array_values(array_filter(
        historyOf($task['instanceId']),
        fn (WorkflowHistoryModel $event): bool => $event->event_type === 'human_task.assigned',
    ));

    expect(assignmentsOf($task['instanceId']))->toBe(['clerk:1' => 'active', 'director:1' => 'active'])
        ->and($state->taskAssignments()[0]->targetType())->toBe('user')
        ->and($state->taskAssignments()[0]->targetId())->toBe('clerk:1')
        ->and($assigned)->toHaveCount(2)
        // MySQL does not keep JSON object key order, so compare without it.
        ->and($assigned[0]->data)->toEqual(['assignee' => 'clerk:1', 'target_type' => 'user', 'target_id' => 'clerk:1']);
});

it('lets only an assigned actor complete or return a task', function (string $method, array $arguments): void {
    $task = startAssignedTask(['assignees' => [['type' => 'user', 'id' => 'clerk:1']]]);

    expect(fn () => app(WorkflowExecutionService::class)->{$method}($task['instanceId'], ...$arguments))
        ->toThrow(NotAssignedToTask::class, 'Actor "stranger:1" is not assigned to the current human task.');

    expect(app(ExecutionRepository::class)->findById($task['instanceId'])->instance()->status())
        ->toBe(WorkflowInstanceStatus::Waiting)
        ->and(assignmentsOf($task['instanceId']))->toBe(['clerk:1' => 'active']);
})->with([
    'complete' => ['completeHumanTask', ['approved', 'stranger:1']],
    'return' => ['returnForClarification', ['stranger:1', 'Missing documents.']],
]);

it('completes the deciding assignment and cancels the others', function (): void {
    $task = startAssignedTask(['assignees' => [
        ['type' => 'user', 'id' => 'clerk:1'],
        ['type' => 'user', 'id' => 'director:1'],
    ]]);

    $state = app(WorkflowExecutionService::class)->completeHumanTask($task['instanceId'], 'approved', 'director:1');

    $statuses = [];

    foreach ($state->taskAssignments() as $assignment) {
        $statuses[$assignment->assignee()] = $assignment->status()->value;
    }

    expect($state->instance()->status())->toBe(WorkflowInstanceStatus::Completed)
        ->and($statuses)->toBe(['clerk:1' => 'cancelled', 'director:1' => 'completed']);
});

it('keeps the assignment snapshot when role membership changes', function (): void {
    $task = startAssignedTask(['assignees' => [['type' => 'role', 'id' => 'reviewers']]]);

    app()->instance(AssigneeResolver::class, new class implements AssigneeResolver
    {
        public function resolve(AssignmentTarget $target, WorkflowInstance $instance): array
        {
            return ['newcomer:1'];
        }
    });

    $service = app(WorkflowExecutionService::class);

    expect(fn () => $service->completeHumanTask($task['instanceId'], 'approved', 'newcomer:1'))
        ->toThrow(NotAssignedToTask::class);

    expect($service->completeHumanTask($task['instanceId'], 'approved', 'clerk:1')->instance()->status())
        ->toBe(WorkflowInstanceStatus::Completed);
});

it('waits without assignees when nobody matches and records it', function (): void {
    app()->instance(AssigneeResolver::class, new class implements AssigneeResolver
    {
        public function resolve(AssignmentTarget $target, WorkflowInstance $instance): array
        {
            return [];
        }
    });

    $task = startAssignedTask(['assignees' => [['type' => 'role', 'id' => 'empty_role']]]);

    expect(assignmentsOf($task['instanceId']))->toBe([])
        ->and(app(ExecutionRepository::class)->findById($task['instanceId'])->instance()->status())
        ->toBe(WorkflowInstanceStatus::Waiting)
        ->and(array_last(historyOf($task['instanceId']))->event_type)->toBe('human_task.unassigned')
        ->and(fn () => app(WorkflowExecutionService::class)->completeHumanTask($task['instanceId'], 'approved', 'clerk:1'))
        ->toThrow(NotAssignedToTask::class);
});

it('refuses role targets with the default resolver', function (): void {
    app()->instance(AssigneeResolver::class, new UserAssigneeResolver);

    expect(fn () => startAssignedTask(['assignees' => [['type' => 'role', 'id' => 'reviewers']]]))
        ->toThrow(UnresolvableAssignmentTarget::class);
});

it('assigns a resubmitted task by the configured policy', function (array $policy, array $expected): void {
    $task = startAssignedTask(['assignees' => [
        ['type' => 'user', 'id' => 'clerk:1'],
        ['type' => 'user', 'id' => 'user:2'],
    ]] + $policy);

    $service = app(WorkflowExecutionService::class);
    $service->returnForClarification($task['instanceId'], 'user:2', 'The site plan is missing.');
    $service->resubmit($task['instanceId'], 'applicant:9');

    expect(assignmentsOf($task['instanceId']))->toBe($expected);
})->with([
    'previous assignee by default' => [[], ['user:2' => 'active']],
    'node assignment' => [['resubmission_assignment' => 'node_assignment'], ['clerk:1' => 'active', 'user:2' => 'active']],
    'specific assignee' => [
        ['resubmission_assignment' => 'specific_assignee', 'specific_assignee' => ['type' => 'user', 'id' => 'director:1']],
        ['director:1' => 'active'],
    ],
]);

it('records the previous assignee as the source of a resubmitted assignment', function (): void {
    $task = startAssignedTask(['assignees' => [['type' => 'user', 'id' => 'clerk:1']]]);
    $service = app(WorkflowExecutionService::class);

    $service->returnForClarification($task['instanceId'], 'clerk:1', 'The site plan is missing.');
    $state = $service->resubmit($task['instanceId'], 'applicant:9');

    $resubmitted = array_last($state->taskAssignments());

    expect($resubmitted->targetType())->toBe('previous_assignee')
        ->and($resubmitted->targetId())->toBe('clerk:1')
        ->and($state->taskAssignments()[0]->status()->value)->toBe('completed');
});

it('cancels active assignments when the workflow is cancelled', function (): void {
    $task = startAssignedTask(['assignees' => [['type' => 'user', 'id' => 'clerk:1']]]);

    app(WorkflowExecutionService::class)->cancel($task['instanceId'], 'admin:1', 'Duplicate application.');

    expect(assignmentsOf($task['instanceId']))->toBe(['clerk:1' => 'cancelled']);
});
