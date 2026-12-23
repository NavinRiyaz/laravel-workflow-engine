<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\DTOs;

use DateTimeImmutable;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

/**
 * One human task a workflow instance waits at (ADR-078, ADR-084).
 */
final readonly class WaitingTaskView
{
    /**
     * @param  list<string>  $outcomes  Outcomes of the task.
     * @param  list<string>  $assignees  Active assignees of the task.
     * @param  array{required: int, received: int}|null  $approvals  Votes of a multi-approval task.
     * @param  array<string, string>  $onBehalfOf  Active delegates => the assignee each acts for.
     */
    public function __construct(
        public PublicId $nodeId,
        public ?string $title,
        public array $outcomes,
        public array $assignees,
        public ?array $approvals,
        public array $onBehalfOf,
        public ?DateTimeImmutable $dueAt = null,
    ) {}
}
