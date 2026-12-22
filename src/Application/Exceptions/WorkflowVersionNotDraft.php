<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use DomainException;

final class WorkflowVersionNotDraft extends DomainException
{
    public static function withId(string $id): self
    {
        return new self(sprintf('Workflow version [%s] is not a draft and cannot be changed.', $id));
    }
}
