<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

final class UnresolvableAssignmentTarget extends RuntimeException
{
    public static function forType(string $type): self
    {
        return new self(sprintf(
            'No assignee resolver handles assignment targets of type "%s". Bind your own AssigneeResolver.',
            $type,
        ));
    }
}
