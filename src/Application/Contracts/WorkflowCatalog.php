<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Contracts;

use NavinPrakash\LaravelWorkflow\Application\DTOs\VersionSummary;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowDefinition;

/**
 * Lists workflows and their versions for a designer (ADR-077).
 */
interface WorkflowCatalog
{
    /**
     * Oldest first. Pass the last workflow's ID as $after to read the
     * next page.
     *
     * @return list<WorkflowDefinition>
     */
    public function workflows(int $limit = 50, ?PublicId $after = null): array;

    /**
     * Newest version first.
     *
     * @return list<VersionSummary>
     */
    public function versionsOf(PublicId $definitionId): array;
}
