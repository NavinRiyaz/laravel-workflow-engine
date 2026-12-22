<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\UseCases;

use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowLayoutRepository;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\DTOs\WorkflowLayout;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\InvalidWorkflowLayout;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowVersionNotFound;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

/**
 * Save where the designer draws a version's nodes. Allowed for any version
 * status and never changes the version (ADR-079).
 */
final readonly class SaveWorkflowLayout
{
    public function __construct(
        private WorkflowVersionRepository $workflowVersions,
        private WorkflowLayoutRepository $layouts,
    ) {}

    /**
     * @param  array<array-key, mixed>  $layout
     *
     * @throws InvalidWorkflowLayout
     */
    public function execute(PublicId $versionId, array $layout): WorkflowLayout
    {
        $version = $this->workflowVersions->findById($versionId)
            ?? throw WorkflowVersionNotFound::withId($versionId->toString());

        $parsed = WorkflowLayout::fromArray($layout);

        $nodeIds = array_map(fn ($node): string => $node->id()->toString(), $version->nodes());
        $unknown = array_diff($parsed->nodeIds(), $nodeIds);

        if ($unknown !== []) {
            throw InvalidWorkflowLayout::because(sprintf(
                'The layout names nodes that are not in this version: %s.',
                implode(', ', $unknown),
            ));
        }

        $this->layouts->save($versionId, $parsed);

        return $parsed;
    }
}
