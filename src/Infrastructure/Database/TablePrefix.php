<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Database;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The validated start of every package table name: an optional PostgreSQL
 * schema and a prefix, e.g. "workflow_" or "workflow." (ADR-087).
 */
final readonly class TablePrefix
{
    private const MAX_LENGTH = 20;

    private const MAX_SCHEMA_LENGTH = 63;

    private const IDENTIFIER = '/^[a-zA-Z_][a-zA-Z0-9_]*$/D';

    /** The schema, a dot, and the prefix: prepend it to a table name. */
    public string $value;

    public function __construct(
        public string $prefix,
        public ?string $schema = null,
    ) {
        if ($prefix === '' && $schema === null) {
            throw new InvalidArgumentException(
                'The workflow table prefix cannot be empty.'
            );
        }

        if (strlen($prefix) > self::MAX_LENGTH) {
            throw new InvalidArgumentException(
                'The workflow table prefix cannot exceed 20 characters.'
            );
        }

        if ($prefix !== '' && ! preg_match(self::IDENTIFIER, $prefix)) {
            throw new InvalidArgumentException(
                'The workflow table prefix may contain only letters, numbers, and underscores, and must start with a letter or underscore.'
            );
        }

        if ($schema !== null && (strlen($schema) > self::MAX_SCHEMA_LENGTH || ! preg_match(self::IDENTIFIER, $schema))) {
            throw new InvalidArgumentException(
                'The workflow database schema may contain only letters, numbers, and underscores, must start with a letter or underscore, and cannot exceed 63 characters.'
            );
        }

        $this->value = ($schema === null ? '' : $schema.'.').$prefix;
    }

    /**
     * Read from config. A schema only exists on PostgreSQL, so it is refused
     * on other databases instead of failing later in a confusing way.
     */
    public static function fromConfig(): self
    {
        $schema = config('laravel-workflow.database_schema');
        $schema = is_string($schema) && $schema !== '' ? $schema : null;

        if ($schema !== null && DB::connection()->getDriverName() !== 'pgsql') {
            throw new InvalidArgumentException(
                'A workflow database schema is only supported on PostgreSQL.'
            );
        }

        return new self((string) config('laravel-workflow.table_prefix', 'workflow_'), $schema);
    }
}
