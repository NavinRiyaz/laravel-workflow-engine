<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Database;

use InvalidArgumentException;

/**
 * Validates and represents the database table prefix used by the package.
 */
final readonly class TablePrefix
{
    private const MAX_LENGTH = 20;

    public function __construct(
        public string $value,
    ) {
        if ($value === '') {
            throw new InvalidArgumentException(
                'The workflow table prefix cannot be empty.'
            );
        }

        if (strlen($value) > self::MAX_LENGTH) {
            throw new InvalidArgumentException(
                'The workflow table prefix cannot exceed 20 characters.'
            );
        }

        if (! preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D', $value)) {
            throw new InvalidArgumentException(
                'The workflow table prefix may contain only letters, numbers, and underscores, and must start with a letter or underscore.'
            );
        }
    }
}
