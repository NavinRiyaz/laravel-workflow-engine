<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use DomainException;

/**
 * Extends DomainException, which callers caught before this class existed.
 */
final class WorkflowFinished extends DomainException
{
    public static function withId(string $id, string $status): self
    {
        return new self(sprintf('Workflow instance [%s] is already %s.', $id, $status));
    }
}
