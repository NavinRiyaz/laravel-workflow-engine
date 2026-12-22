<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Contracts;

use DateTimeImmutable;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionState;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Events\WorkflowEvent;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

interface ExecutionRepository
{
    /**
     * Persist a new workflow execution.
     *
     * The initial execution revision must be zero.
     */
    public function create(ExecutionState $state): ExecutionState;

    /**
     * Retrieve an execution and all its persisted state.
     */
    public function findById(PublicId $id): ?ExecutionState;

    /**
     * Persist execution state atomically.
     *
     * The expected revision protects against concurrent modifications.
     * The returned state contains the incremented revision.
     */
    public function save(
        ExecutionState $state,
        int $expectedRevision,
    ): ExecutionState;

    /**
     * Atomically claim a ready execution token for a worker.
     */
    public function claimToken(
        ExecutionState $state,
        PublicId $tokenId,
        PublicId $claimId,
        DateTimeImmutable $now,
        int $leaseDurationSeconds,
        int $maxAttempts,
    ): ExecutionState;

    /**
     * Renew an active worker's lease without incrementing execution revision.
     */
    public function heartbeatToken(
        PublicId $instanceId,
        PublicId $tokenId,
        PublicId $claimId,
        DateTimeImmutable $now,
        int $leaseDurationSeconds,
    ): ExecutionState;

    /**
     * Atomically recover an expired execution token.
     *
     * When the token has no attempts left the workflow fails instead, and
     * $attemptsExceededEvent is recorded with that failure.
     */
    public function recoverToken(
        ExecutionState $state,
        PublicId $tokenId,
        PublicId $newClaimId,
        DateTimeImmutable $now,
        int $leaseDurationSeconds,
        int $maxAttempts,
        ?WorkflowEvent $attemptsExceededEvent = null,
    ): ExecutionState;

    /**
     * Persist execution results only when the supplied worker still owns the token.
     */
    public function saveClaimed(
        ExecutionState $state,
        int $expectedRevision,
        PublicId $tokenId,
        PublicId $claimId,
        DateTimeImmutable $now,
    ): ExecutionState;
}
