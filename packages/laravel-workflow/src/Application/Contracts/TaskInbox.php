<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Contracts;

use NavinPrakash\LaravelWorkflow\Application\DTOs\OpenTask;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

/**
 * Lists the human tasks waiting for an actor (ADR-075).
 *
 * The host decides whose tasks a user may list; public IDs are not
 * authorization credentials.
 */
interface TaskInbox
{
    /**
     * Oldest assignment first. Pass the last task's assignment ID as
     * $after to read the next page.
     *
     * @return list<OpenTask>
     */
    public function openTasksFor(string $assignee, int $limit = 50, ?PublicId $after = null): array;
}
