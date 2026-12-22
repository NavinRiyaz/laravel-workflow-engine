<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

final class WorkflowDefinitionRetired extends RuntimeException
{
    public static function withKey(string $key): self
    {
        return new self(sprintf('Workflow [%s] is retired and cannot receive new versions.', $key));
    }
}
