<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

final class LoopLimitReached extends RuntimeException
{
    public static function forOutcome(string $outcome): self
    {
        return new self(sprintf(
            'The outcome "%s" cannot be chosen again: its loop has reached its iteration limit.',
            $outcome,
        ));
    }
}
