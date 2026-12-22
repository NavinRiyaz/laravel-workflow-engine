<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\UseCases;

use DomainException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ActionHandlerNotFound;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\InvalidWorkflowGraph;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowVersionNotFound;
use NavinPrakash\LaravelWorkflow\Application\Services\ActionHandlerRegistry;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Services\GraphValidator;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\GraphValidationResult;

/**
 * Check a version against every publication rule without publishing it.
 */
final readonly class ValidateWorkflowVersion
{
    public function __construct(
        private WorkflowVersionRepository $workflowVersions,
        private GraphValidator $graphValidator,
        private ActionHandlerRegistry $actionHandlers,
    ) {}

    /**
     * @throws InvalidWorkflowGraph
     * @throws ActionHandlerNotFound
     */
    public function execute(PublicId $versionId): void
    {
        $version = $this->workflowVersions->findById($versionId)
            ?? throw WorkflowVersionNotFound::withId($versionId->toString());

        $this->validate($version);
    }

    /**
     * @throws InvalidWorkflowGraph
     * @throws ActionHandlerNotFound
     */
    public function validate(WorkflowVersion $version): GraphValidationResult
    {
        try {
            $result = $this->graphValidator->validate($version);
        } catch (DomainException $exception) {
            throw InvalidWorkflowGraph::because($exception->getMessage(), $exception);
        }

        foreach ($version->nodes() as $node) {
            $action = $node->action();

            if ($node->type()->isAction() && $action !== null && ! $this->actionHandlers->has($action)) {
                throw ActionHandlerNotFound::forAction($action);
            }
        }

        return $result;
    }
}
