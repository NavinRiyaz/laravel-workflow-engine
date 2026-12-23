<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

/**
 * Several human tasks wait in parallel branches, so the caller must say
 * which one it means (ADR-084).
 */
final class HumanTaskNotSpecified extends RuntimeException
{
    public static function forInstance(string $instanceId): self
    {
        return new self(sprintf(
            'Workflow instance [%s] waits at several human tasks; name the task to act on.',
            $instanceId,
        ));
    }
}
