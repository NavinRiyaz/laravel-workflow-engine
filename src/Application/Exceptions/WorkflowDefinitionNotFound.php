<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

final class WorkflowDefinitionNotFound extends RuntimeException
{
    public static function withKey(string $key): self
    {
        return new self(sprintf('Workflow [%s] was not found.', $key));
    }

    public static function withId(string $id): self
    {
        return new self(sprintf('Workflow definition [%s] was not found.', $id));
    }
}
