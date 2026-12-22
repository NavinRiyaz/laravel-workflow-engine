<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

final class ExecutionAttemptsExceededException extends RuntimeException
{
    public static function forToken(string $tokenId, int $maxAttempts): self
    {
        return new self(
            "Execution token [{$tokenId}] has reached its maximum of [{$maxAttempts}] attempts."
        );
    }
}
