<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\UseCases;

use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ActionHandlerNotFound;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowVersionNotFound;
use NavinPrakash\LaravelWorkflow\Application\Services\ActionHandlerRegistry;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Services\GraphValidator;

final readonly class PublishWorkflowVersion
{
    public function __construct(
        private WorkflowVersionRepository $workflowVersions,
        private GraphValidator $graphValidator,
        private ActionHandlerRegistry $actionHandlers,
    ) {}

    public function execute(PublicId $versionId): void
    {
        $version = $this->workflowVersions->findById($versionId);

        if ($version === null) {
            throw WorkflowVersionNotFound::withId(
                $versionId->toString()
            );
        }

        $validationResult = $this->graphValidator->validate($version);

        $this->ensureActionsAreRegistered($version);

        $version->publish($validationResult);

        $this->workflowVersions->save($version);
    }

    private function ensureActionsAreRegistered(WorkflowVersion $version): void
    {
        foreach ($version->nodes() as $node) {
            $action = $node->action();

            if ($node->type()->isAction() && $action !== null && ! $this->actionHandlers->has($action)) {
                throw ActionHandlerNotFound::forAction($action);
            }
        }
    }
}
