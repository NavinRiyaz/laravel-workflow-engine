<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Contracts;

use NavinPrakash\LaravelWorkflow\Application\Exceptions\DraftVersionAlreadyExists;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowVersionConcurrencyException;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;

interface WorkflowVersionRepository
{
    public function findById(PublicId $id): ?WorkflowVersion;

    /**
     * The definition's version with the highest number, in any status.
     */
    public function findLatestForDefinition(PublicId $definitionId): ?WorkflowVersion;

    /**
     * A new version receives the next number of its definition (ADR-077).
     *
     * @throws DraftVersionAlreadyExists
     * @throws WorkflowVersionConcurrencyException
     */
    public function save(WorkflowVersion $version): WorkflowVersion;
}
