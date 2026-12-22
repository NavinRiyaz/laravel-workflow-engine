<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use DomainException;
use Throwable;

/**
 * A graph a designer saved or asked to publish breaks a graph rule. The
 * message explains the rule, so the designer can show it.
 */
final class InvalidWorkflowGraph extends DomainException
{
    public static function because(string $reason, ?Throwable $previous = null): self
    {
        return new self($reason, previous: $previous);
    }
}
