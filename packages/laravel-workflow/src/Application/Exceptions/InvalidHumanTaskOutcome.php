<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

final class InvalidHumanTaskOutcome extends RuntimeException
{
    public static function forOutcome(string $outcome): self
    {
        return new self(sprintf(
            'The outcome "%s" is not allowed for the current human task.',
            $outcome,
        ));
    }
}
