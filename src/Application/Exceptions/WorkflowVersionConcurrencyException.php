<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

final class WorkflowVersionConcurrencyException extends RuntimeException
{
    public static function forVersion(string $versionId): self
    {
        return new self(
            "Workflow version [{$versionId}] has been modified by another operation. Reload it and try again."
        );
    }
}
