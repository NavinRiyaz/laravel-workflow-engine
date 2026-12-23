<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Infrastructure\Assignment\RoleTable;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\TablePrefix;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

/**
 * Asks where the workflow tables go (ADR-087) and where the host keeps its
 * roles (ADR-088), saves the answers in .env and runs the migrations.
 * Tables that already exist are never moved.
 */
final class InstallCommand extends Command
{
    protected $signature = 'workflow:install';

    protected $description = 'Choose the database schema and roles table for workflows and run the migrations';

    public function handle(): int
    {
        $current = TablePrefix::fromConfig();
        $chosen = $current;

        if (Schema::hasTable($current->value.'definitions')) {
            $this->components->info("The workflow tables are already installed ({$current->value}definitions).");
            $this->line('  To use another schema or prefix, move the tables yourself first.');
        } elseif (DB::connection()->getDriverName() === 'pgsql') {
            $chosen = $this->askLocation($current);
        }

        $roles = RoleTable::fromConfig() === null ? $this->askRoles() : null;

        $values = $this->environmentValues($current, $chosen, $roles);

        if ($values !== [] && ! $this->saveToEnvironment($values)) {
            return self::FAILURE;
        }

        $this->applyToConfig($chosen, $roles);
        $this->components->info("Workflow tables are named like {$chosen->value}instances.");

        return $this->offerMigrations();
    }

    private function askLocation(TablePrefix $current): TablePrefix
    {
        $location = select(
            label: 'Where should the workflow tables be created?',
            options: ['schema' => 'A separate PostgreSQL schema', 'default' => 'The default schema (public)'],
            default: $current->schema === null ? 'default' : 'schema',
        );

        $prefix = $current->prefix === '' ? 'workflow_' : $current->prefix;

        if ($location === 'default') {
            return new TablePrefix($prefix);
        }

        $schema = text(
            label: 'Schema name',
            default: $current->schema ?? 'workflow',
            required: true,
            validate: fn (string $value): ?string => $this->invalid(fn () => new TablePrefix('', $value)),
        );

        $withoutPrefix = confirm(
            label: "Leave out the table prefix, so tables are named {$schema}.instances?",
            default: true,
        );

        return new TablePrefix($withoutPrefix ? '' : $prefix, $schema);
    }

    /** The host's roles table, or null to assign people only. Never creates a table. */
    private function askRoles(): ?RoleTable
    {
        $source = select(
            label: 'Do workflows assign tasks to roles from one of your tables?',
            options: ['table' => 'Yes, from my roles table', 'none' => 'No, assign people only'],
            default: 'none',
        );

        if ($source === 'none') {
            return null;
        }

        $table = text(
            label: 'Roles table (schema.table is allowed)',
            required: true,
            validate: fn (string $value): ?string => $this->missingTable($value),
        );
        $idColumn = text(
            label: 'Column saved in workflows (the role id)',
            default: 'id',
            required: true,
            validate: fn (string $value): ?string => $this->missingColumn($table, $value),
        );
        $labelColumn = text(
            label: 'Column with the role name shown in the designer',
            default: 'name',
            required: true,
            validate: fn (string $value): ?string => $this->missingColumn($table, $value),
        );
        $membersTable = text(
            label: 'Table linking users to roles (leave empty to resolve roles in your own AssigneeResolver)',
            validate: fn (string $value): ?string => $value === '' ? null : $this->missingTable($value),
        );

        if ($membersTable === '') {
            return new RoleTable($table, $idColumn, $labelColumn);
        }

        $userColumn = text(
            label: "Column in {$membersTable} with the user id",
            default: 'user_id',
            required: true,
            validate: fn (string $value): ?string => $this->missingColumn($membersTable, $value),
        );
        $roleColumn = text(
            label: "Column in {$membersTable} with the role id ({$table}.{$idColumn})",
            default: 'role_id',
            required: true,
            validate: fn (string $value): ?string => $this->missingColumn($membersTable, $value),
        );

        return new RoleTable($table, $idColumn, $labelColumn, $membersTable, $userColumn, $roleColumn);
    }

    /**
     * @return array<string, string>
     */
    private function environmentValues(TablePrefix $current, TablePrefix $chosen, ?RoleTable $roles): array
    {
        $values = [];

        if ($chosen->value !== $current->value) {
            $values['WORKFLOW_DB_SCHEMA'] = $chosen->schema ?? '';
            $values['WORKFLOW_TABLE_PREFIX'] = $chosen->prefix;
        }

        if ($roles !== null) {
            $values['WORKFLOW_ROLES_TABLE'] = $roles->table;
            $values['WORKFLOW_ROLES_ID_COLUMN'] = $roles->idColumn;
            $values['WORKFLOW_ROLES_LABEL_COLUMN'] = $roles->labelColumn;

            if ($roles->membersTable !== null) {
                $values['WORKFLOW_ROLE_MEMBERS_TABLE'] = $roles->membersTable;
                $values['WORKFLOW_ROLE_MEMBERS_USER_COLUMN'] = $roles->membersUserColumn;
                $values['WORKFLOW_ROLE_MEMBERS_ROLE_COLUMN'] = $roles->membersRoleColumn;
            }
        }

        return $values;
    }

    /**
     * @param  array<string, string>  $values
     */
    private function saveToEnvironment(array $values): bool
    {
        $this->line('  Add these lines to .env, here and on every server:');
        foreach ($values as $key => $value) {
            $this->line("    {$key}={$value}");
        }

        if (! confirm(label: 'Write them to .env now?', default: true)) {
            $this->components->warn('Nothing was written. Add the lines yourself, then run php artisan migrate.');

            return false;
        }

        $path = $this->laravel->environmentFilePath();
        $contents = is_file($path) ? (string) file_get_contents($path) : '';

        foreach ($values as $key => $value) {
            $line = "{$key}={$value}";
            $pattern = "/^{$key}=.*$/m";

            $contents = preg_match($pattern, $contents) === 1
                ? (string) preg_replace($pattern, $line, $contents)
                : ltrim(rtrim($contents, "\n")."\n{$line}\n", "\n");
        }

        file_put_contents($path, $contents);
        $this->components->info('Saved to .env.');

        if ($this->laravel->configurationIsCached()) {
            $this->components->warn('Your configuration is cached: run php artisan config:clear.');
        }

        return true;
    }

    private function applyToConfig(TablePrefix $chosen, ?RoleTable $roles): void
    {
        config([
            'laravel-workflow.database_schema' => $chosen->schema,
            'laravel-workflow.table_prefix' => $chosen->prefix,
        ]);

        if ($roles !== null) {
            config(['laravel-workflow.roles' => [
                'table' => $roles->table,
                'id_column' => $roles->idColumn,
                'label_column' => $roles->labelColumn,
                'members_table' => $roles->membersTable,
                'members_user_column' => $roles->membersUserColumn,
                'members_role_column' => $roles->membersRoleColumn,
            ]]);
        }
    }

    private function offerMigrations(): int
    {
        if (confirm(label: 'Run the migrations now?', default: true)) {
            return $this->call('migrate');
        }

        $this->line('  Run php artisan migrate when you are ready.');

        return self::SUCCESS;
    }

    private function missingTable(string $table): ?string
    {
        return $this->invalid(fn () => new RoleTable($table, 'id', 'name'))
            ?? (Schema::hasTable($table) ? null : "The table {$table} does not exist. Run your own migrations first.");
    }

    private function missingColumn(string $table, string $column): ?string
    {
        return $this->invalid(fn () => new RoleTable($table, $column, 'name'))
            ?? (Schema::hasColumn($table, $column) ? null : "The table {$table} has no column {$column}.");
    }

    /** The validation message, or null when the value is accepted. */
    private function invalid(callable $check): ?string
    {
        try {
            $check();

            return null;
        } catch (InvalidArgumentException $exception) {
            return $exception->getMessage();
        }
    }
}
