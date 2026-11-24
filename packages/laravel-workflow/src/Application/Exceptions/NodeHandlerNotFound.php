<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

final class NodeHandlerNotFound extends RuntimeException
{
    public static function forType(string $type): self
    {
        return new self(sprintf(
            'No handler is registered for workflow node type "%s".',
            $type,
        ));
    }
}
