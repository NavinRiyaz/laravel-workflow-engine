<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Application\Contracts\Clock;
use NavinPrakash\LaravelWorkflow\Application\Contracts\NodeHandler;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionInput;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionResult;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ExecutionTokenOwnershipException;
use NavinPrakash\LaravelWorkflow\Application\Services\NodeHandlerRegistry;
use NavinPrakash\LaravelWorkflow\Application\Services\WorkflowExecutionService;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\ExecutionTokenStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\NodeExecutionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowInstanceStatus;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Services\GraphValidator;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\ExecutionTokenModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\NodeExecutionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowDefinitionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowInstanceModel;

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);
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
        new NodeType('custom.task'),
        ['label' => 'Approve application'],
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

    $handler = new class($clock) implements NodeHandler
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

    $registry = app(NodeHandlerRegistry::class);

    $registry->register(new NodeType('custom.task'), $handler);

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
        ->and($finalState->instance()->executionContext()->data())
        ->toBe([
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
        ->and($taskExecution->output())
        ->toBe([
            'approved' => true,
            'reviewer' => 'test-reviewer',
        ]);

    $instanceModel = WorkflowInstanceModel::query()
        ->where('public_id', $initialState->instance()->id()->toString())
        ->firstOrFail();

    expect($instanceModel->status)
        ->toBe(WorkflowInstanceStatus::Completed->value)
        ->and($instanceModel->context)
        ->toBe([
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
                ->from('workflow_nodes')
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
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode($taskId, new NodeType('custom.approval'), []));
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

    $handler = new class implements NodeHandler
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

    app(NodeHandlerRegistry::class)->register(
        new NodeType('custom.approval'),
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
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode($taskId, new NodeType('custom.failing'), []));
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

    $handler = new class implements NodeHandler
    {
        public function handle(ExecutionInput $input): ExecutionResult
        {
            throw new RuntimeException('Simulated approval service failure.');
        }
    };

    app(NodeHandlerRegistry::class)->register(
        new NodeType('custom.failing'),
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

it('fails safely when a task has multiple outgoing transitions', function (): void {
    $definitionId = PublicId::fromString((string) Str::uuid7());
    $versionId = PublicId::fromString((string) Str::uuid7());

    $startId = PublicId::fromString((string) Str::uuid7());
    $taskId = PublicId::fromString((string) Str::uuid7());
    $approvedEndId = PublicId::fromString((string) Str::uuid7());
    $rejectedEndId = PublicId::fromString((string) Str::uuid7());

    WorkflowDefinitionModel::query()->create([
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode($taskId, new NodeType('custom.branching'), []));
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
        [],
    ));

    $version->addTransition(new WorkflowTransition(
        PublicId::fromString((string) Str::uuid7()),
        $taskId,
        $rejectedEndId,
        TransitionType::Exclusive,
        [],
    ));

    $repository = app(WorkflowVersionRepository::class);

    $version = $repository->save($version);

    $validationResult = (new GraphValidator)->validate($version);

    $version->publish($validationResult);

    $repository->save($version);

    $handler = new class implements NodeHandler
    {
        public function handle(ExecutionInput $input): ExecutionResult
        {
            return ExecutionResult::completed([
                'processed' => true,
            ]);
        }
    };

    app(NodeHandlerRegistry::class)->register(
        new NodeType('custom.branching'),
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
            'The sequential execution engine requires exactly one outgoing transition per non-end node.',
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
        'public_id' => $definitionId->toString(),
        'status' => 'active',
    ]);

    $version = new WorkflowVersion($versionId, $definitionId);

    $version->addNode(new WorkflowNode($startId, NodeType::start(), []));
    $version->addNode(new WorkflowNode(
        $taskId,
        new NodeType('custom.recoverable'),
        [],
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

    $handler = new class($clock) implements NodeHandler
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

    app(NodeHandlerRegistry::class)->register(
        new NodeType('custom.recoverable'),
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
        ->and($finalState->instance()->executionContext()->data())
        ->toBe([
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
