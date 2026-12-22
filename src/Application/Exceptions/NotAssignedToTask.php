<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

final class NotAssignedToTask extends RuntimeException
{
    public static function forActor(string $actor): self
    {
        return new self(sprintf(
            'Actor "%s" is not assigned to the current human task.',
            $actor,
        ));
    }
}
