<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Contracts;

use NavinPrakash\LaravelWorkflow\Application\DTOs\HistoryEntry;
use NavinPrakash\LaravelWorkflow\Application\DTOs\WorkflowInstanceView;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

/**
 * Reads workflow instances and their history for runtime screens (ADR-078).
 *
 * The host decides who may read which instance; public IDs are not
 * authorization credentials.
 */
interface WorkflowInstanceReader
{
    public function find(PublicId $instanceId): ?WorkflowInstanceView;

    /**
     * The workflows of one business record, newest first.
     *
     * @return list<WorkflowInstanceView>
     */
    public function forSubject(string $subjectType, string $subjectId): array;

    /**
     * Oldest event first.
     *
     * @return list<HistoryEntry>
     */
    public function history(PublicId $instanceId): array;
}
