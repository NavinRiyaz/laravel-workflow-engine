<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Application\Exceptions\ExecutionConcurrencyException;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Infrastructure\Repositories\EloquentExecutionRepository;

it('executes a concurrent token claim worker', function (): void {
    if (getenv('WORKFLOW_CLAIM_WORKER') !== '1') {
        $this->markTestSkipped(
            'This test is executed only by the concurrency test harness.'
        );
    }

    $requiredEnvironment = [
        'WORKFLOW_CLAIM_INSTANCE_ID',
        'WORKFLOW_CLAIM_TOKEN_ID',
        'WORKFLOW_CLAIM_ID',
        'WORKFLOW_CLAIM_EXPECTED_REVISION',
        'WORKFLOW_CLAIM_READY_FILE',
        'WORKFLOW_CLAIM_GATE_FILE',
        'WORKFLOW_CLAIM_RESULT_FILE',
        'WORKFLOW_CLAIM_NOW',
    ];

    $values = [];

    foreach ($requiredEnvironment as $key) {
        $value = getenv($key);

        if ($value === false || $value === '') {
            throw new RuntimeException(
                sprintf('Missing worker environment variable: %s', $key)
            );
        }

        $values[$key] = $value;
    }

    $repository = new EloquentExecutionRepository;

    $instanceId = PublicId::fromString(
        $values['WORKFLOW_CLAIM_INSTANCE_ID']
    );

    $tokenId = PublicId::fromString(
        $values['WORKFLOW_CLAIM_TOKEN_ID']
    );

    $claimId = PublicId::fromString(
        $values['WORKFLOW_CLAIM_ID']
    );

    // Both workers must load the same revision before the race begins.
    $state = $repository->findById($instanceId)
        ?? throw new RuntimeException('Workflow instance not found.');

    if ($state->revision() !== (int) $values['WORKFLOW_CLAIM_EXPECTED_REVISION']) {
        throw new RuntimeException('Unexpected workflow execution revision.');
    }

    // Tell the parent that this worker has loaded its snapshot.
    file_put_contents(
        $values['WORKFLOW_CLAIM_READY_FILE'],
        'ready',
        LOCK_EX,
    );

    // Wait until the parent releases both workers simultaneously.
    $deadline = microtime(true) + 20;

    while (! is_file($values['WORKFLOW_CLAIM_GATE_FILE'])) {
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Timed out waiting for the claim race barrier.');
        }

        usleep(10_000);
    }

    try {
        $repository->claimToken(
            state: $state,
            tokenId: $tokenId,
            claimId: $claimId,
            now: new DateTimeImmutable($values['WORKFLOW_CLAIM_NOW']),
            leaseDurationSeconds: 60,
            maxAttempts: 3,
        );

        $result = [
            'status' => 'claimed',
            'claim_id' => $claimId->toString(),
        ];
    } catch (ExecutionConcurrencyException) {
        $result = [
            'status' => 'conflict',
            'claim_id' => $claimId->toString(),
        ];
    }

    file_put_contents(
        $values['WORKFLOW_CLAIM_RESULT_FILE'],
        json_encode($result, JSON_THROW_ON_ERROR),
        LOCK_EX,
    );

    expect($result['status'])->toBeIn(['claimed', 'conflict']);
});
