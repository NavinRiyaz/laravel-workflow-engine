<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\UseCases;

use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowLayoutRepository;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\DTOs\WorkflowLayout;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowVersionNotFound;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

final readonly class GetWorkflowLayout
{
    public function __construct(
        private WorkflowVersionRepository $workflowVersions,
        private WorkflowLayoutRepository $layouts,
    ) {}

    /**
     * The saved layout without positions of nodes the graph no longer has
     * (ADR-079), or an empty layout.
     */
    public function execute(PublicId $versionId): WorkflowLayout
    {
        $version = $this->workflowVersions->findById($versionId)
            ?? throw WorkflowVersionNotFound::withId($versionId->toString());

        $layout = $this->layouts->find($versionId) ?? WorkflowLayout::empty();

        return $layout->onlyNodes(array_values(array_map(
            fn ($node): string => $node->id()->toString(),
            $version->nodes(),
        )));
    }
}
