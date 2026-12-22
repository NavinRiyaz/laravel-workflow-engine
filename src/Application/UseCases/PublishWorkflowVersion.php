<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\UseCases;

use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ActionHandlerNotFound;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\InvalidWorkflowGraph;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowVersionNotDraft;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowVersionNotFound;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowVersionStatus;

final readonly class PublishWorkflowVersion
{
    public function __construct(
        private WorkflowVersionRepository $workflowVersions,
        private ValidateWorkflowVersion $validator,
    ) {}

    /**
     * @throws InvalidWorkflowGraph
     * @throws ActionHandlerNotFound
     */
    public function execute(PublicId $versionId): void
    {
        $version = $this->workflowVersions->findById($versionId)
            ?? throw WorkflowVersionNotFound::withId($versionId->toString());

        if ($version->status() !== WorkflowVersionStatus::Draft) {
            throw WorkflowVersionNotDraft::withId($versionId->toString());
        }

        $version->publish($this->validator->validate($version));

        $this->workflowVersions->save($version);
    }
}
