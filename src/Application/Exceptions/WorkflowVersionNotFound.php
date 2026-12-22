<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

final class WorkflowVersionNotFound extends RuntimeException
{
    public static function withId(string $id): self
    {
        return new self(
            sprintf('Workflow version [%s] was not found.', $id)
        );
    }
}
