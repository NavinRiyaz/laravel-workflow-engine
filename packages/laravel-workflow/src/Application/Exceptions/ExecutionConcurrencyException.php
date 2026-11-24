<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

final class ExecutionConcurrencyException extends RuntimeException
{
    public static function forInstance(string $instanceId): self
    {
        return new self(
            "Workflow instance [{$instanceId}] has been modified by another operation. Reload it and try again."
        );
    }
}
