<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Contracts;

use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowKeyAlreadyExists;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowDefinition;

interface WorkflowDefinitionRepository
{
    public function findById(PublicId $id): ?WorkflowDefinition;

    public function findByKey(string $key): ?WorkflowDefinition;

    /**
     * @throws WorkflowKeyAlreadyExists
     */
    public function save(WorkflowDefinition $definition): void;
}
