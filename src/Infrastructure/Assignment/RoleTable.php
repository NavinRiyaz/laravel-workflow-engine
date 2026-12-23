<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Assignment;

use InvalidArgumentException;

/**
 * Where the host keeps its roles and who has them (ADR-088), read from the
 * "roles" config. Every name is a validated identifier, optionally
 * schema-qualified, so it can never carry SQL.
 */
final readonly class RoleTable
{
    private const TABLE = '/^[a-zA-Z_][a-zA-Z0-9_]*(\.[a-zA-Z_][a-zA-Z0-9_]*)?$/D';

    private const COLUMN = '/^[a-zA-Z_][a-zA-Z0-9_]*$/D';

    public function __construct(
        public string $table,
        public string $idColumn,
        public string $labelColumn,
        public ?string $membersTable = null,
        public string $membersUserColumn = 'user_id',
        public string $membersRoleColumn = 'role_id',
    ) {
        foreach ([$table, $membersTable] as $name) {
            if ($name !== null && preg_match(self::TABLE, $name) !== 1) {
                throw new InvalidArgumentException(sprintf('The roles config names an invalid table "%s".', $name));
            }
        }

        foreach ([$idColumn, $labelColumn, $membersUserColumn, $membersRoleColumn] as $column) {
            if (preg_match(self::COLUMN, $column) !== 1) {
                throw new InvalidArgumentException(sprintf('The roles config names an invalid column "%s".', $column));
            }
        }
    }

    /** Null when the host keeps no roles table. */
    public static function fromConfig(): ?self
    {
        $table = config('laravel-workflow.roles.table');

        if (! is_string($table) || $table === '') {
            return null;
        }

        $members = config('laravel-workflow.roles.members_table');

        return new self(
            table: $table,
            idColumn: (string) config('laravel-workflow.roles.id_column', 'id'),
            labelColumn: (string) config('laravel-workflow.roles.label_column', 'name'),
            membersTable: is_string($members) && $members !== '' ? $members : null,
            membersUserColumn: (string) config('laravel-workflow.roles.members_user_column', 'user_id'),
            membersRoleColumn: (string) config('laravel-workflow.roles.members_role_column', 'role_id'),
        );
    }
}
