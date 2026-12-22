<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

final class WorkflowNotReturned extends RuntimeException
{
    public static function forInstance(string $instanceId): self
    {
        return new self(sprintf(
            'Workflow execution [%s] has not been returned for clarification.',
            $instanceId,
        ));
    }
}
