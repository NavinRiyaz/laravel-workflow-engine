<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Contracts;

use NavinPrakash\LaravelWorkflow\Application\DTOs\WorkflowLayout;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

/**
 * Stores editor layouts apart from workflow graphs (ADR-079).
 */
interface WorkflowLayoutRepository
{
    public function find(PublicId $versionId): ?WorkflowLayout;

    /**
     * Replace the version's layout; the last save wins.
     */
    public function save(PublicId $versionId, WorkflowLayout $layout): void;
}
