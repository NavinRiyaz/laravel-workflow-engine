<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\UseCases;

use NavinPrakash\LaravelWorkflow\Application\Contracts\IdentifierGenerator;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowDefinitionRepository;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowKeyAlreadyExists;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowDefinition;

final readonly class CreateWorkflowDefinition
{
    public function __construct(
        private WorkflowDefinitionRepository $workflowDefinitions,
        private IdentifierGenerator $identifiers,
    ) {}

    /**
     * @throws WorkflowKeyAlreadyExists
     */
    public function execute(string $key, string $name): WorkflowDefinition
    {
        $definition = new WorkflowDefinition($this->identifiers->generate(), $key, $name);

        $this->workflowDefinitions->save($definition);

        return $definition;
    }
}
