<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

final class WorkflowKeyAlreadyExists extends RuntimeException
{
    public static function forKey(string $key): self
    {
        return new self(sprintf('A workflow with the key [%s] already exists.', $key));
    }
}
