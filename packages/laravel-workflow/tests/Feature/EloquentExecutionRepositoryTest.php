<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionState;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ExecutionAttemptsExceededException;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ExecutionConcurrencyException;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ExecutionTokenOwnershipException;
use NavinPrakash\LaravelWorkflow\Application\Services\WorkflowExecutionService;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Aggregates\WorkflowInstance;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\ExecutionToken;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Entities\NodeExecution;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\ExecutionTokenStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\NodeExecutionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowEventType;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowInstanceStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Events\WorkflowEvent;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\ExecutionTokenModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\NodeExecutionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\OutboxMessageModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowDefinitionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowHistoryModel;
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
        // MySQL does not keep JSON object key order, so compare without it.
        ->and($saved->nodeExecutions()[0]->output())
        ->toEqual($output);
});

it('persists and restores an active execution lease', function (): void {
    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $claimId = PublicId::fromString((string) Str::uuid7());

    $claimedAt = new DateTimeImmutable('2026-11-26T10:00:00+00:00');

    $heartbeatAt = new DateTimeImmutable('2026-11-26T10:00:30+00:00');

    $created->instance()->start();

    $token = $created->executionTokens()[0];

    $token->ready();
    $token->claim($claimId, $claimedAt, 60);
    $token->heartbeat($claimId, $heartbeatAt, 60);

    $saved = $this->repository->save($created, 0);

    $restoredToken = $saved->executionTokens()[0];
    $lease = $restoredToken->lease();

    expect($saved->revision())->toBe(1)
        ->and($restoredToken->status())
        ->toBe(ExecutionTokenStatus::Running)
        ->and($restoredToken->attemptCount())->toBe(1)
        ->and($lease)->not->toBeNull()
        ->and($lease->claimId()->toString())
        ->toBe($claimId->toString())
        ->and($lease->claimedAt()->getTimestamp())
        ->toBe($claimedAt->getTimestamp())
        ->and($lease->heartbeatAt()->getTimestamp())
        ->toBe($heartbeatAt->getTimestamp())
        ->and($lease->expiresAt()->getTimestamp())
        ->toBe($heartbeatAt->modify('+60 seconds')->getTimestamp());

    $model = ExecutionTokenModel::query()
        ->where('public_id', $restoredToken->id()->toString())
        ->firstOrFail();

    expect($model->claim_id)->toBe($claimId->toString())
        ->and($model->attempt_count)->toBe(1)
        ->and($model->lease_expires_at)->not->toBeNull();
});

it('clears a completed token lease while preserving its attempt count', function (): void {
    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $created->instance()->start();

    $token = $created->executionTokens()[0];

    $token->ready();
    $token->claim(
        PublicId::fromString((string) Str::uuid7()),
        new DateTimeImmutable('2026-11-26T10:00:00+00:00'),
        60,
    );

    $claimed = $this->repository->save($created, 0);

    $claimedToken = $claimed->executionTokens()[0];

    $claimedToken->complete();

    $completed = $this->repository->save($claimed, 1);

    $restoredToken = $completed->executionTokens()[0];

    expect($completed->revision())->toBe(2)
        ->and($restoredToken->status())
        ->toBe(ExecutionTokenStatus::Completed)
        ->and($restoredToken->attemptCount())->toBe(1)
        ->and($restoredToken->lease())->toBeNull();

    $model = ExecutionTokenModel::query()
        ->where('public_id', $restoredToken->id()->toString())
        ->firstOrFail();

    expect($model->claim_id)->toBeNull()
        ->and($model->claimed_at)->toBeNull()
        ->and($model->heartbeat_at)->toBeNull()
        ->and($model->lease_expires_at)->toBeNull()
        ->and($model->attempt_count)->toBe(1);
});

it('recovers a token after its execution lease expires', function (): void {
    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $originalClaimId = PublicId::fromString((string) Str::uuid7());
    $newClaimId = PublicId::fromString((string) Str::uuid7());

    $claimedAt = new DateTimeImmutable('2026-11-26T10:00:00+00:00');
    $recoveredAt = $claimedAt->modify('+61 seconds');

    $created->instance()->start();
    $created->nodeExecutions()[0]->start();

    $token = $created->executionTokens()[0];
    $token->ready();
    $token->claim($originalClaimId, $claimedAt, 60);

    $claimed = $this->repository->save($created, 0);

    $recovered = $this->repository->recoverToken(
        state: $claimed,
        tokenId: $token->id(),
        newClaimId: $newClaimId,
        now: $recoveredAt,
        leaseDurationSeconds: 60,
        maxAttempts: 3,
    );

    $recoveredToken = $recovered->executionTokens()[0];
    $lease = $recoveredToken->lease();

    expect($recovered->revision())->toBe(2)
        ->and($recoveredToken->status())
        ->toBe(ExecutionTokenStatus::Running)
        ->and($recoveredToken->attemptCount())->toBe(2)
        ->and($lease)->not->toBeNull()
        ->and($lease->claimId()->toString())
        ->toBe($newClaimId->toString())
        ->and($lease->claimedAt()->getTimestamp())
        ->toBe($recoveredAt->getTimestamp())
        ->and($recovered->nodeExecutions()[0]->status())
        ->toBe(NodeExecutionStatus::Running);
});

it('does not recover a token while its execution lease is still active', function (): void {
    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $originalClaimId = PublicId::fromString((string) Str::uuid7());

    $claimedAt = new DateTimeImmutable('2026-11-26T10:00:00+00:00');
    $recoveryAttemptAt = $claimedAt->modify('+30 seconds');

    $created->instance()->start();
    $created->nodeExecutions()[0]->start();

    $token = $created->executionTokens()[0];
    $token->ready();
    $token->claim($originalClaimId, $claimedAt, 60);

    $claimed = $this->repository->save($created, 0);

    expect(fn () => $this->repository->recoverToken(
        state: $claimed,
        tokenId: $token->id(),
        newClaimId: PublicId::fromString((string) Str::uuid7()),
        now: $recoveryAttemptAt,
        leaseDurationSeconds: 60,
        maxAttempts: 1,
    ))->toThrow(
        DomainException::class,
        'An execution token cannot be recovered before its lease expires.',
    );

    $persisted = $this->repository->findById($claimed->instance()->id());

    expect($persisted)->not->toBeNull()
        ->and($persisted->revision())->toBe(1)
        ->and($persisted->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Running)
        ->and($persisted->executionTokens()[0]->attemptCount())->toBe(1)
        ->and($persisted->executionTokens()[0]->lease()->claimId()->toString())
        ->toBe($originalClaimId->toString());
});

it('fails the execution atomically when recovery attempts are exhausted', function (): void {
    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $claimId = PublicId::fromString((string) Str::uuid7());

    $claimedAt = new DateTimeImmutable('2026-11-26T10:00:00+00:00');
    $recoveryAt = $claimedAt->modify('+61 seconds');

    $created->instance()->start();
    $created->nodeExecutions()[0]->start();

    $token = $created->executionTokens()[0];
    $token->ready();
    $token->claim($claimId, $claimedAt, 60);

    $claimed = $this->repository->save($created, 0);

    expect(fn () => $this->repository->recoverToken(
        state: $claimed,
        tokenId: $token->id(),
        newClaimId: PublicId::fromString((string) Str::uuid7()),
        now: $recoveryAt,
        leaseDurationSeconds: 60,
        maxAttempts: 1,
    ))->toThrow(ExecutionAttemptsExceededException::class);

    $persisted = $this->repository->findById(
        $claimed->instance()->id()
    );

    expect($persisted)->not->toBeNull()
        ->and($persisted->revision())->toBe(2)
        ->and($persisted->instance()->status())
        ->toBe(WorkflowInstanceStatus::Failed)
        ->and($persisted->nodeExecutions()[0]->status())
        ->toBe(NodeExecutionStatus::Failed)
        ->and($persisted->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Failed)
        ->and($persisted->executionTokens()[0]->attemptCount())->toBe(1)
        ->and($persisted->executionTokens()[0]->lease())->toBeNull();
});

it('rejects a heartbeat from the previous worker after token recovery', function (): void {
    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $originalClaimId = PublicId::fromString((string) Str::uuid7());
    $newClaimId = PublicId::fromString((string) Str::uuid7());

    $claimedAt = new DateTimeImmutable('2026-11-26T10:00:00+00:00');
    $recoveredAt = $claimedAt->modify('+61 seconds');
    $staleHeartbeatAt = $recoveredAt->modify('+1 second');

    $created->instance()->start();
    $created->nodeExecutions()[0]->start();

    $token = $created->executionTokens()[0];
    $token->ready();
    $token->claim($originalClaimId, $claimedAt, 60);

    $claimed = $this->repository->save($created, 0);

    $recovered = $this->repository->recoverToken(
        state: $claimed,
        tokenId: $token->id(),
        newClaimId: $newClaimId,
        now: $recoveredAt,
        leaseDurationSeconds: 60,
        maxAttempts: 3,
    );

    expect(fn () => $this->repository->heartbeatToken(
        instanceId: $recovered->instance()->id(),
        tokenId: $token->id(),
        claimId: $originalClaimId,
        now: $staleHeartbeatAt,
        leaseDurationSeconds: 60,
    ))->toThrow(ExecutionTokenOwnershipException::class);

    $persisted = $this->repository->findById(
        $recovered->instance()->id(),
    );

    expect($persisted)->not->toBeNull()
        ->and($persisted->revision())->toBe(2)
        ->and($persisted->executionTokens()[0]->status())
        ->toBe(ExecutionTokenStatus::Running)
        ->and($persisted->executionTokens()[0]->attemptCount())
        ->toBe(2)
        ->and($persisted->executionTokens()[0]->lease()->claimId()->toString())
        ->toBe($newClaimId->toString())
        ->and($persisted->executionTokens()[0]->lease()->heartbeatAt()->getTimestamp())
        ->toBe($recoveredAt->getTimestamp());
});

it('allows only one independent worker to claim a token concurrently', function (): void {
    if ((getenv('WORKFLOW_TEST_DB_CONNECTION') ?: 'sqlite') !== 'pgsql') {
        $this->markTestSkipped(
            'Concurrent token claims require PostgreSQL row-level locking.'
        );
    }

    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $created->instance()->start();
    $created->nodeExecutions()[0]->start();
    $created->executionTokens()[0]->ready();

    $ready = $this->repository->save($created, 0);

    $instanceId = $ready->instance()->id()->toString();
    $tokenId = $ready->executionTokens()[0]->id()->toString();

    $projectRoot = dirname(__DIR__, 4);
    $directory = sys_get_temp_dir()
        .'/laravel-workflow-claim-'
        .Str::uuid7();

    if (! mkdir($directory, 0700, true)) {
        throw new RuntimeException('Could not create worker directory.');
    }

    $gateFile = $directory.'/gate';

    $workers = [];
    $processes = [];

    try {
        for ($index = 1; $index <= 2; $index++) {
            $workers[$index] = [
                'claim_id' => (string) Str::uuid7(),
                'ready_file' => $directory."/worker-{$index}.ready",
                'result_file' => $directory."/worker-{$index}.json",
            ];

            $environment = getenv();

            $environment['WORKFLOW_CLAIM_WORKER'] = '1';
            $environment['WORKFLOW_CLAIM_INSTANCE_ID'] = $instanceId;
            $environment['WORKFLOW_CLAIM_TOKEN_ID'] = $tokenId;
            $environment['WORKFLOW_CLAIM_ID'] = $workers[$index]['claim_id'];
            $environment['WORKFLOW_CLAIM_EXPECTED_REVISION'] = '1';
            $environment['WORKFLOW_CLAIM_READY_FILE'] = $workers[$index]['ready_file'];
            $environment['WORKFLOW_CLAIM_GATE_FILE'] = $gateFile;
            $environment['WORKFLOW_CLAIM_RESULT_FILE'] = $workers[$index]['result_file'];
            $environment['WORKFLOW_CLAIM_NOW'] = '2026-11-30T10:00:00+00:00';

            $command = [
                PHP_BINARY,
                $projectRoot.'/vendor/bin/pest',
                '--configuration='.$projectRoot
                .'/packages/laravel-workflow/phpunit.xml',
                '--test-directory=packages/laravel-workflow/tests',
                '--filter=executes.*concurrent.*token.*claim.*worker',
            ];

            $pipes = [];

            $process = proc_open(
                $command,
                [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ],
                $pipes,
                $projectRoot,
                $environment,
            );

            if (! is_resource($process)) {
                throw new RuntimeException(
                    sprintf('Could not start worker %d.', $index)
                );
            }

            fclose($pipes[0]);

            $processes[$index] = [
                'process' => $process,
                'pipes' => $pipes,
            ];
        }

        // Do not release either worker until both have loaded revision 1.
        $deadline = microtime(true) + 30;

        while (
            ! is_file($workers[1]['ready_file'])
            || ! is_file($workers[2]['ready_file'])
        ) {
            if (microtime(true) >= $deadline) {
                $diagnostics = [];

                foreach ($processes as $index => $worker) {
                    stream_set_blocking($worker['pipes'][1], false);
                    stream_set_blocking($worker['pipes'][2], false);

                    $stdout = stream_get_contents($worker['pipes'][1]);
                    $stderr = stream_get_contents($worker['pipes'][2]);

                    $status = proc_get_status($worker['process']);

                    $diagnostics[] = sprintf(
                        "Worker %d:\nRunning: %s\nExit code: %s\nSTDOUT:\n%s\nSTDERR:\n%s",
                        $index,
                        $status['running'] ? 'yes' : 'no',
                        (string) $status['exitcode'],
                        $stdout,
                        $stderr,
                    );
                }

                throw new RuntimeException(
                    "Timed out waiting for both workers to load their snapshots.\n\n"
                    .implode("\n\n", $diagnostics)
                );
            }

            usleep(10_000);
        }

        // Release both independent processes.
        if (! touch($gateFile)) {
            throw new RuntimeException('Could not release the worker barrier.');
        }

        $results = [];

        foreach ($processes as $index => $worker) {
            $stdout = stream_get_contents($worker['pipes'][1]);
            $stderr = stream_get_contents($worker['pipes'][2]);

            fclose($worker['pipes'][1]);
            fclose($worker['pipes'][2]);

            $exitCode = proc_close($worker['process']);

            $processes[$index]['process'] = null;
            $processes[$index]['pipes'] = [];

            if ($exitCode !== 0) {
                throw new RuntimeException(
                    sprintf(
                        "Worker %d failed with exit code %d.\nSTDOUT:\n%s\nSTDERR:\n%s",
                        $index,
                        $exitCode,
                        $stdout,
                        $stderr,
                    )
                );
            }

            $resultFile = $workers[$index]['result_file'];

            if (! is_file($resultFile)) {
                throw new RuntimeException(
                    sprintf('Worker %d did not produce a result.', $index)
                );
            }

            $results[] = json_decode(
                file_get_contents($resultFile),
                true,
                flags: JSON_THROW_ON_ERROR,
            );
        }

        $claimed = array_values(array_filter(
            $results,
            static fn (array $result): bool => $result['status'] === 'claimed',
        ));

        $conflicts = array_values(array_filter(
            $results,
            static fn (array $result): bool => $result['status'] === 'conflict',
        ));

        expect($claimed)->toHaveCount(1)
            ->and($conflicts)->toHaveCount(1);

        $persisted = $this->repository->findById(
            $ready->instance()->id()
        );

        expect($persisted)->not->toBeNull()
            ->and($persisted->revision())->toBe(2)
            ->and($persisted->executionTokens()[0]->status())
            ->toBe(ExecutionTokenStatus::Running)
            ->and($persisted->executionTokens()[0]->attemptCount())
            ->toBe(1)
            ->and($persisted->executionTokens()[0]->lease()->claimId()->toString())
            ->toBe($claimed[0]['claim_id']);
    } finally {
        foreach ($processes as $worker) {
            if (is_resource($worker['process'])) {
                proc_terminate($worker['process']);

                foreach ($worker['pipes'] as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }

                proc_close($worker['process']);
            }
        }

        foreach (glob($directory.'/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($directory);
    }
});

it('persists and restores workflow cancellation metadata', function (): void {
    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $cancelledAt = new DateTimeImmutable('2026-12-02T10:15:30+05:30');

    $created->instance()->cancel(
        cancelledAt: $cancelledAt,
        cancelledBy: ' user:123 ',
        reason: ' Application withdrawn by the institution. ',
    );

    $saved = $this->repository->save($created, 0);

    expect($saved->revision())->toBe(1)
        ->and($saved->instance()->status())
        ->toBe(WorkflowInstanceStatus::Cancelled)
        ->and($saved->instance()->cancelledAt())
        ->not->toBeNull()
        ->and($saved->instance()->cancelledAt()->getTimestamp())
        ->toBe($cancelledAt->getTimestamp())
        ->and($saved->instance()->cancelledAt()->getTimezone()->getName())
        ->toBe('UTC')
        ->and($saved->instance()->cancelledBy())
        ->toBe('user:123')
        ->and($saved->instance()->cancellationReason())
        ->toBe('Application withdrawn by the institution.');

    $restored = $this->repository->findById(
        $saved->instance()->id()
    );

    expect($restored)->not->toBeNull()
        ->and($restored->revision())->toBe(1)
        ->and($restored->instance()->status())
        ->toBe(WorkflowInstanceStatus::Cancelled)
        ->and($restored->instance()->cancelledAt()->getTimestamp())
        ->toBe($cancelledAt->getTimestamp())
        ->and($restored->instance()->cancelledAt()->getTimezone()->getName())
        ->toBe('UTC')
        ->and($restored->instance()->cancelledBy())
        ->toBe('user:123')
        ->and($restored->instance()->cancellationReason())
        ->toBe('Application withdrawn by the institution.');
});

it('rejects a stale worker result when cancellation commits first', function (): void {
    if ((getenv('WORKFLOW_TEST_DB_CONNECTION') ?: 'sqlite') !== 'pgsql') {
        $this->markTestSkipped(
            'Cancellation concurrency requires PostgreSQL row-level locking.'
        );
    }

    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $created->instance()->start();
    $created->nodeExecutions()[0]->start();
    $created->executionTokens()[0]->ready();

    $ready = $this->repository->save($created, 0);

    $tokenId = $ready->executionTokens()[0]->id();
    $claimId = PublicId::fromString((string) Str::uuid7());
    $claimedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));

    $claimed = $this->repository->claimToken(
        state: $ready,
        tokenId: $tokenId,
        claimId: $claimId,
        now: $claimedAt,
        leaseDurationSeconds: 60,
        maxAttempts: 3,
    );

    $instanceId = $claimed->instance()->id()->toString();

    $projectRoot = dirname(__DIR__, 4);
    $directory = sys_get_temp_dir()
        .'/laravel-workflow-cancellation-'
        .Str::uuid7();

    if (! mkdir($directory, 0700, true)) {
        throw new RuntimeException('Could not create worker directory.');
    }

    $readyFile = $directory.'/worker.ready';
    $gateFile = $directory.'/gate';
    $resultFile = $directory.'/worker.json';

    $process = null;
    $pipes = [];

    try {
        $environment = getenv();

        $environment['WORKFLOW_STALE_RESULT_WORKER'] = '1';
        $environment['WORKFLOW_STALE_INSTANCE_ID'] = $instanceId;
        $environment['WORKFLOW_STALE_TOKEN_ID'] = $tokenId->toString();
        $environment['WORKFLOW_STALE_EXPECTED_REVISION'] = (string) $claimed->revision();
        $environment['WORKFLOW_STALE_READY_FILE'] = $readyFile;
        $environment['WORKFLOW_STALE_GATE_FILE'] = $gateFile;
        $environment['WORKFLOW_STALE_RESULT_FILE'] = $resultFile;
        $environment['WORKFLOW_STALE_NOW'] = $claimedAt
            ->modify('+30 seconds')
            ->format(DATE_ATOM);

        $command = [
            PHP_BINARY,
            $projectRoot.'/vendor/bin/pest',
            '--configuration='.$projectRoot
            .'/packages/laravel-workflow/phpunit.xml',
            '--test-directory=packages/laravel-workflow/tests',
            '--filter=executes.*stale.*worker.*result.*after.*cancellation',
        ];

        $process = proc_open(
            $command,
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $projectRoot,
            $environment,
        );

        if (! is_resource($process)) {
            throw new RuntimeException('Could not start the stale worker.');
        }

        fclose($pipes[0]);

        // Wait until the independent worker has loaded revision 2.
        $deadline = microtime(true) + 30;

        while (! is_file($readyFile)) {
            if (microtime(true) >= $deadline) {
                $status = proc_get_status($process);

                stream_set_blocking($pipes[1], false);
                stream_set_blocking($pipes[2], false);

                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);

                throw new RuntimeException(
                    "Timed out waiting for the stale worker snapshot.\n"
                    .'Running: '.($status['running'] ? 'yes' : 'no')."\n"
                    ."STDOUT:\n{$stdout}\nSTDERR:\n{$stderr}"
                );
            }

            usleep(10_000);
        }

        // Cancellation commits before the stale worker is released.
        $cancelled = app(WorkflowExecutionService::class)->cancel(
            instanceId: $claimed->instance()->id(),
            cancelledBy: 'system:concurrency-test',
            reason: 'Testing cancellation against a stale worker result.',
        );

        expect($cancelled->revision())->toBe(3)
            ->and($cancelled->instance()->status())
            ->toBe(WorkflowInstanceStatus::Cancelled);

        if (! touch($gateFile)) {
            throw new RuntimeException('Could not release the stale worker.');
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        $pipes = [];

        $exitCode = proc_close($process);
        $process = null;

        if ($exitCode !== 0) {
            throw new RuntimeException(
                "Stale worker failed with exit code {$exitCode}.\n"
                ."STDOUT:\n{$stdout}\nSTDERR:\n{$stderr}"
            );
        }

        if (! is_file($resultFile)) {
            throw new RuntimeException('The stale worker did not produce a result.');
        }

        $result = json_decode(
            file_get_contents($resultFile),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        expect($result['status'])->toBe('conflict');

        $persisted = $this->repository->findById(
            $claimed->instance()->id()
        );

        expect($persisted)->not->toBeNull()
            ->and($persisted->revision())->toBe(3)
            ->and($persisted->instance()->status())
            ->toBe(WorkflowInstanceStatus::Cancelled)
            ->and($persisted->instance()->cancelledBy())
            ->toBe('system:concurrency-test')
            ->and($persisted->executionTokens()[0]->status())
            ->toBe(ExecutionTokenStatus::Cancelled)
            ->and($persisted->executionTokens()[0]->lease())
            ->toBeNull()
            ->and($persisted->nodeExecutions()[0]->status())
            ->toBe(NodeExecutionStatus::Cancelled);
    } finally {
        if (is_resource($process)) {
            proc_terminate($process);

            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }

            proc_close($process);
        }

        foreach (glob($directory.'/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($directory);
    }
});

it('cancels the latest workflow state when the worker commits first', function (): void {
    if ((getenv('WORKFLOW_TEST_DB_CONNECTION') ?: 'sqlite') !== 'pgsql') {
        $this->markTestSkipped(
            'Cancellation concurrency requires PostgreSQL row-level locking.'
        );
    }

    $created = $this->repository->create(
        makeExecutionState(
            $this->workflowVersionId,
            $this->startNodeId,
        )
    );

    $created->instance()->start();
    $created->nodeExecutions()[0]->start();
    $created->executionTokens()[0]->ready();

    $ready = $this->repository->save($created, 0);

    $tokenId = $ready->executionTokens()[0]->id();
    $claimId = PublicId::fromString((string) Str::uuid7());
    $claimedAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));

    $claimed = $this->repository->claimToken(
        state: $ready,
        tokenId: $tokenId,
        claimId: $claimId,
        now: $claimedAt,
        leaseDurationSeconds: 60,
        maxAttempts: 3,
    );

    $instanceId = $claimed->instance()->id()->toString();

    $projectRoot = dirname(__DIR__, 4);
    $directory = sys_get_temp_dir()
        .'/laravel-workflow-worker-first-'
        .Str::uuid7();

    if (! mkdir($directory, 0700, true)) {
        throw new RuntimeException('Could not create worker directory.');
    }

    $readyFile = $directory.'/worker.ready';
    $gateFile = $directory.'/gate';
    $resultFile = $directory.'/worker.json';

    $process = null;
    $pipes = [];

    try {
        $environment = getenv();

        $environment['WORKFLOW_STALE_RESULT_WORKER'] = '1';
        $environment['WORKFLOW_STALE_INSTANCE_ID'] = $instanceId;
        $environment['WORKFLOW_STALE_TOKEN_ID'] = $tokenId->toString();
        $environment['WORKFLOW_STALE_EXPECTED_REVISION'] = (string) $claimed->revision();
        $environment['WORKFLOW_STALE_READY_FILE'] = $readyFile;
        $environment['WORKFLOW_STALE_GATE_FILE'] = $gateFile;
        $environment['WORKFLOW_STALE_RESULT_FILE'] = $resultFile;
        $environment['WORKFLOW_STALE_NOW'] = $claimedAt
            ->modify('+30 seconds')
            ->format(DATE_ATOM);

        $command = [
            PHP_BINARY,
            $projectRoot.'/vendor/bin/pest',
            '--configuration='.$projectRoot
            .'/packages/laravel-workflow/phpunit.xml',
            '--test-directory=packages/laravel-workflow/tests',
            '--filter=executes.*stale.*worker.*result.*after.*cancellation',
        ];

        $process = proc_open(
            $command,
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $projectRoot,
            $environment,
        );

        if (! is_resource($process)) {
            throw new RuntimeException('Could not start the worker.');
        }

        fclose($pipes[0]);

        // Wait until the worker has loaded its revision 2 snapshot.
        $deadline = microtime(true) + 30;

        while (! is_file($readyFile)) {
            if (microtime(true) >= $deadline) {
                $status = proc_get_status($process);

                stream_set_blocking($pipes[1], false);
                stream_set_blocking($pipes[2], false);

                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);

                throw new RuntimeException(
                    "Timed out waiting for the worker snapshot.\n"
                    .'Running: '.($status['running'] ? 'yes' : 'no')."\n"
                    ."STDOUT:\n{$stdout}\nSTDERR:\n{$stderr}"
                );
            }

            usleep(10_000);
        }

        // Release the worker before requesting cancellation.
        if (! touch($gateFile)) {
            throw new RuntimeException('Could not release the worker.');
        }

        // Wait until the worker has written its result.
        $deadline = microtime(true) + 30;

        while (! is_file($resultFile)) {
            if (microtime(true) >= $deadline) {
                $status = proc_get_status($process);

                stream_set_blocking($pipes[1], false);
                stream_set_blocking($pipes[2], false);

                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);

                throw new RuntimeException(
                    "Timed out waiting for the worker result.\n"
                    .'Running: '.($status['running'] ? 'yes' : 'no')."\n"
                    ."STDOUT:\n{$stdout}\nSTDERR:\n{$stderr}"
                );
            }

            usleep(10_000);
        }

        // The worker must exit successfully before cancellation begins.
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        $pipes = [];

        $exitCode = proc_close($process);
        $process = null;

        if ($exitCode !== 0) {
            throw new RuntimeException(
                "Worker failed with exit code {$exitCode}.\n"
                ."STDOUT:\n{$stdout}\nSTDERR:\n{$stderr}"
            );
        }

        $result = json_decode(
            file_get_contents($resultFile),
            true,
            flags: JSON_THROW_ON_ERROR,
        );

        expect($result['status'])->toBe('saved');

        // The worker has committed revision 3.
        $workerCompleted = $this->repository->findById(
            $claimed->instance()->id()
        );

        expect($workerCompleted)->not->toBeNull()
            ->and($workerCompleted->revision())->toBe(3)
            ->and($workerCompleted->instance()->status())
            ->toBe(WorkflowInstanceStatus::Running)
            ->and($workerCompleted->executionTokens()[0]->status())
            ->toBe(ExecutionTokenStatus::Completed)
            ->and($workerCompleted->nodeExecutions()[0]->status())
            ->toBe(NodeExecutionStatus::Completed);

        // Cancellation must load the latest state, not the parent's stale revision 2.
        $cancelled = app(WorkflowExecutionService::class)->cancel(
            instanceId: $claimed->instance()->id(),
            cancelledBy: 'system:concurrency-test',
            reason: 'Testing cancellation after worker completion.',
        );

        expect($cancelled->revision())->toBe(4)
            ->and($cancelled->instance()->status())
            ->toBe(WorkflowInstanceStatus::Cancelled)
            ->and($cancelled->instance()->cancelledBy())
            ->toBe('system:concurrency-test')
            ->and($cancelled->instance()->cancellationReason())
            ->toBe('Testing cancellation after worker completion.')
            ->and($cancelled->executionTokens()[0]->status())
            ->toBe(ExecutionTokenStatus::Completed)
            ->and($cancelled->executionTokens()[0]->lease())
            ->toBeNull()
            ->and($cancelled->nodeExecutions()[0]->status())
            ->toBe(NodeExecutionStatus::Completed);

        // Confirm the final state is persisted.
        $persisted = $this->repository->findById(
            $claimed->instance()->id()
        );

        expect($persisted)->not->toBeNull()
            ->and($persisted->revision())->toBe(4)
            ->and($persisted->instance()->status())
            ->toBe(WorkflowInstanceStatus::Cancelled)
            ->and($persisted->instance()->cancelledBy())
            ->toBe('system:concurrency-test')
            ->and($persisted->executionTokens()[0]->status())
            ->toBe(ExecutionTokenStatus::Completed)
            ->and($persisted->nodeExecutions()[0]->status())
            ->toBe(NodeExecutionStatus::Completed);
    } finally {
        if (is_resource($process)) {
            proc_terminate($process);

            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }

            proc_close($process);
        }

        foreach (glob($directory.'/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($directory);
    }
});

function makeWorkflowEvent(
    PublicId $instanceId,
    WorkflowEventType $type,
    ?PublicId $nodeExecutionId = null,
): WorkflowEvent {
    return new WorkflowEvent(
        id: PublicId::fromString((string) Str::uuid7()),
        workflowInstanceId: $instanceId,
        type: $type,
        occurredAt: new DateTimeImmutable('2026-12-22T12:00:00+05:30'),
        data: ['reason' => 'test'],
        actor: 'user:1',
        nodeExecutionId: $nodeExecutionId,
    );
}

it('writes pending events to history and the outbox with the state change', function (): void {
    $state = makeExecutionState($this->workflowVersionId, $this->startNodeId);
    $event = makeWorkflowEvent(
        $state->instance()->id(),
        WorkflowEventType::WorkflowStarted,
        $state->nodeExecutions()[0]->id(),
    );

    $created = $this->repository->create($state->withEvent($event));

    $history = WorkflowHistoryModel::query()->sole();
    $outbox = OutboxMessageModel::query()->sole();

    expect($created->pendingEvents())->toBe([])
        ->and($this->repository->findById($created->instance()->id())?->pendingEvents())->toBe([])
        ->and($history->public_id)->toBe($event->id()->toString())
        ->and($history->event_type)->toBe('workflow.started')
        ->and($history->actor)->toBe('user:1')
        ->and($history->data)->toBe(['reason' => 'test'])
        ->and($history->node_execution_id)->toBe(NodeExecutionModel::query()->sole()->id)
        ->and($history->occurred_at->format(DATE_ATOM))->toBe('2026-12-22T06:30:00+00:00')
        ->and($outbox->public_id)->toBe($event->id()->toString())
        ->and($outbox->dispatched_at)->toBeNull()
        ->and($outbox->attempts)->toBe(0)
        ->and($outbox->payload)->toMatchArray([
            'event_id' => $event->id()->toString(),
            'event_type' => 'workflow.started',
            'workflow_instance_id' => $state->instance()->id()->toString(),
            'node_execution_id' => $state->nodeExecutions()[0]->id()->toString(),
            'actor' => 'user:1',
            'data' => ['reason' => 'test'],
            'occurred_at' => '2026-12-22T06:30:00+00:00',
        ]);
});

it('rolls back the state change when its events cannot be written', function (): void {
    $created = $this->repository->create(
        makeExecutionState($this->workflowVersionId, $this->startNodeId)
    );

    $created->instance()->start();

    $event = makeWorkflowEvent(
        $created->instance()->id(),
        WorkflowEventType::WorkflowStarted,
        PublicId::fromString((string) Str::uuid7()),
    );

    expect(fn () => $this->repository->save($created->withEvent($event), 0))
        ->toThrow(LogicException::class, 'A workflow event references an unknown node execution.');

    $persisted = $this->repository->findById($created->instance()->id());

    expect($persisted?->instance()->status())->toBe(WorkflowInstanceStatus::Pending)
        ->and($persisted?->revision())->toBe(0)
        ->and(WorkflowHistoryModel::query()->count())->toBe(0)
        ->and(OutboxMessageModel::query()->count())->toBe(0);
});

it('records the failure event only when recovery attempts are exhausted', function (int $maxAttempts, int $expectedEvents): void {
    $created = $this->repository->create(
        makeExecutionState($this->workflowVersionId, $this->startNodeId)
    );

    $claimedAt = new DateTimeImmutable('2026-11-26T10:00:00+00:00');

    $created->instance()->start();
    $created->nodeExecutions()[0]->start();

    $token = $created->executionTokens()[0];
    $token->ready();
    $token->claim(PublicId::fromString((string) Str::uuid7()), $claimedAt, 60);

    $claimed = $this->repository->save($created, 0);

    try {
        $this->repository->recoverToken(
            state: $claimed,
            tokenId: $token->id(),
            newClaimId: PublicId::fromString((string) Str::uuid7()),
            now: $claimedAt->modify('+61 seconds'),
            leaseDurationSeconds: 60,
            maxAttempts: $maxAttempts,
            attemptsExceededEvent: makeWorkflowEvent(
                $claimed->instance()->id(),
                WorkflowEventType::WorkflowFailed,
            ),
        );
    } catch (ExecutionAttemptsExceededException) {
        // Expected when no attempts are left.
    }

    expect(WorkflowHistoryModel::query()->where('event_type', 'workflow.failed')->count())
        ->toBe($expectedEvents);
})->with([
    'attempts exhausted' => [1, 1],
    'attempts remaining' => [3, 0],
]);
