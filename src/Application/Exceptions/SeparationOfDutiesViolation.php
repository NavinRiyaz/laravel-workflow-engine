<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

/**
 * An actor the task's separation of duties excludes (ADR-083).
 */
final class SeparationOfDutiesViolation extends RuntimeException
{
    public static function forActor(string $actor, string $rule): self
    {
        return new self(match ($rule) {
            'exclude_starter' => sprintf('"%s" started this workflow and may not decide this task.', $actor),
            default => sprintf('"%s" decided an earlier task and may not decide this one.', $actor),
        });
    }
}
