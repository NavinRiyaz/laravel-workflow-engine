<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Contracts;

use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;

interface WorkflowVersionRepository
{
    public function findById(PublicId $id): ?WorkflowVersion;

    public function save(WorkflowVersion $version): WorkflowVersion;
}
