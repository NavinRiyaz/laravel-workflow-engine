<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

final class HumanTaskNotWaiting extends RuntimeException
{
    public static function forInstance(string $instanceId): self
    {
        return new self(sprintf(
            'Workflow execution [%s] is not waiting at a human task.',
            $instanceId,
        ));
    }
}
