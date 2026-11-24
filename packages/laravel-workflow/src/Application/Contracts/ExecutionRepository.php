<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Contracts;

use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionState;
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
}
