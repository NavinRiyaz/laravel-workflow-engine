<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

final class ActionHandlerNotFound extends RuntimeException
{
    public static function forAction(string $action): self
    {
        return new self(sprintf(
            'No handler is registered for workflow action "%s".',
            $action,
        ));
    }
}
