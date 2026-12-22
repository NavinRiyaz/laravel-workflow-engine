<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use InvalidArgumentException;

final class InvalidWorkflowLayout extends InvalidArgumentException
{
    public static function because(string $reason): self
    {
        return new self($reason);
    }
}
