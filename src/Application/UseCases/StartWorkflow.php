<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\UseCases;

use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowCatalog;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowDefinitionRepository;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionState;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\NoPublishedVersion;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowDefinitionNotFound;
use NavinPrakash\LaravelWorkflow\Application\Services\WorkflowExecutionService;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowVersionStatus;

/**
 * Start a workflow by key on its latest published version and run it
 * until it waits or ends (ADR-078).
 */
final readonly class StartWorkflow
{
    public function __construct(
        private WorkflowDefinitionRepository $workflowDefinitions,
        private WorkflowCatalog $catalog,
        private WorkflowExecutionService $executions,
    ) {}

    /**
     * @param  array<array-key, mixed>  $context
     *
     * @throws NoPublishedVersion
     */
    public function execute(string $workflowKey, string $subjectType, string $subjectId, array $context = [], ?string $startedBy = null): ExecutionState
    {
        $definition = $this->workflowDefinitions->findByKey($workflowKey)
            ?? throw WorkflowDefinitionNotFound::withKey($workflowKey);

        // Versions are listed newest first.
        foreach ($this->catalog->versionsOf($definition->id()) as $version) {
            if ($version->status() === WorkflowVersionStatus::Published) {
                $state = $this->executions->start($version->id(), $subjectType, $subjectId, $context, $startedBy);

                return $this->executions->run($state->instance()->id());
            }
        }

        throw NoPublishedVersion::forWorkflow($workflowKey);
    }
}
