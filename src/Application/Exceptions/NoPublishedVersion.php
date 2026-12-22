<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

final class NoPublishedVersion extends RuntimeException
{
    public static function forWorkflow(string $key): self
    {
        return new self(sprintf('Workflow [%s] has no published version to start.', $key));
    }
}
