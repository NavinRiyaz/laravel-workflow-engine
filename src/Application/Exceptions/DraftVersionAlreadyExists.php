<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

final class DraftVersionAlreadyExists extends RuntimeException
{
    public static function forDefinition(string $definitionId): self
    {
        return new self(sprintf(
            'Workflow definition [%s] already has a draft version. Edit or publish it first.',
            $definitionId,
        ));
    }
}
