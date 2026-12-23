<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\TablePrefix;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

/**
 * Asks where the workflow tables go, saves the answer in .env and runs the
 * migrations (ADR-087). Tables that already exist are never moved.
 */
final class InstallCommand extends Command
{
    protected $signature = 'workflow:install';

    protected $description = 'Choose the database schema for the workflow tables and run the migrations';

    public function handle(): int
    {
        $current = TablePrefix::fromConfig();

        if (Schema::hasTable($current->value.'definitions')) {
            $this->components->info("The workflow tables are already installed ({$current->value}definitions).");
            $this->line('  To use another schema or prefix, move the tables yourself first.');

            return $this->offerMigrations();
        }

        $chosen = DB::connection()->getDriverName() === 'pgsql' ? $this->askLocation($current) : $current;

        if ($chosen->value !== $current->value && ! $this->saveToEnvironment($chosen)) {
            return self::FAILURE;
        }

        config([
            'laravel-workflow.database_schema' => $chosen->schema,
            'laravel-workflow.table_prefix' => $chosen->prefix,
        ]);

        $this->components->info("Workflow tables will be named like {$chosen->value}instances.");

        return $this->offerMigrations();
    }

    private function askLocation(TablePrefix $current): TablePrefix
    {
        $location = select(
            label: 'Where should the workflow tables be created?',
            options: ['schema' => 'A separate PostgreSQL schema', 'default' => 'The default schema (public)'],
            default: $current->schema === null ? 'default' : 'schema',
        );

        if ($location === 'default') {
            return new TablePrefix($current->prefix === '' ? 'workflow_' : $current->prefix);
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

        return new TablePrefix($withoutPrefix ? '' : ($current->prefix === '' ? 'workflow_' : $current->prefix), $schema);
    }

    private function saveToEnvironment(TablePrefix $chosen): bool
    {
        $values = [
            'WORKFLOW_DB_SCHEMA' => $chosen->schema ?? '',
            'WORKFLOW_TABLE_PREFIX' => $chosen->prefix,
        ];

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

    private function offerMigrations(): int
    {
        if (confirm(label: 'Run the migrations now?', default: true)) {
            return $this->call('migrate');
        }

        $this->line('  Run php artisan migrate when you are ready.');

        return self::SUCCESS;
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
