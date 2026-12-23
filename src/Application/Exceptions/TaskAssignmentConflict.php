<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

/**
 * A reassignment or delegation that would break the task's seats (ADR-082).
 */
final class TaskAssignmentConflict extends RuntimeException
{
    public static function notAssigned(string $actor): self
    {
        return new self(sprintf('"%s" has no active assignment on this task.', $actor));
    }

    public static function alreadyAssigned(string $actor): self
    {
        return new self(sprintf('"%s" is already assigned to this task.', $actor));
    }

    public static function alreadyDecided(string $actor): self
    {
        return new self(sprintf('"%s" has already decided this task.', $actor));
    }

    public static function delegateCannotDelegate(): self
    {
        return new self('A delegate cannot delegate the task again.');
    }

    public static function noDelegation(string $actor): self
    {
        return new self(sprintf('"%s" has no delegation on this task to take back.', $actor));
    }
}
