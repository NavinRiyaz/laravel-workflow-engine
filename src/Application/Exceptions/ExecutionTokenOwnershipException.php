<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Exceptions;

use RuntimeException;

final class ExecutionTokenOwnershipException extends RuntimeException
{
    public static function forToken(string $tokenId): self
    {
        return new self(
            "Worker ownership of execution token [{$tokenId}] is invalid or has expired."
        );
    }
}
