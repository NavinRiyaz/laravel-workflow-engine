<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use LogicException;

/**
 * Extends LogicException, which callers caught before this class existed.
 */
final class WorkflowExecutionNotFound extends LogicException
{
    public static function withId(string $id): self
    {
        return new self(sprintf('Workflow instance [%s] was not found.', $id));
    }
}
