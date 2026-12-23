<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NavinPrakash\LaravelWorkflow\Application\Contracts\TaskInbox;
use NavinPrakash\LaravelWorkflow\Application\Services\WorkflowExecutionService;
use NavinPrakash\LaravelWorkflow\Application\UseCases\CreateDraftVersion;
use NavinPrakash\LaravelWorkflow\Application\UseCases\CreateWorkflowDefinition;
use NavinPrakash\LaravelWorkflow\Application\UseCases\PublishWorkflowVersion;
use NavinPrakash\LaravelWorkflow\Application\UseCases\SaveDraftGraph;
use NavinPrakash\LaravelWorkflow\Application\UseCases\StartWorkflow;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowDefinitionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\TablePrefix;

const INSTALL_SCHEMA = 'wf_install_test';

function onPostgres(): bool
{
    return (getenv('WORKFLOW_TEST_DB_CONNECTION') ?: 'sqlite') === 'pgsql';
}

beforeEach(function (): void {
    Artisan::call('db:wipe', ['--force' => true]);

    $this->environmentPath = sys_get_temp_dir().'/workflow-install-'.uniqid();
    mkdir($this->environmentPath);
    file_put_contents($this->environmentPath.'/.env', "APP_NAME=Sample\nWORKFLOW_DB_SCHEMA=old\n");
    app()->useEnvironmentPath($this->environmentPath);

    if (onPostgres()) {
        DB::statement('DROP SCHEMA IF EXISTS '.INSTALL_SCHEMA.' CASCADE');
    }
});

afterEach(function (): void {
    if (onPostgres()) {
        DB::statement('DROP SCHEMA IF EXISTS '.INSTALL_SCHEMA.' CASCADE');
    }

    @unlink($this->environmentPath.'/.env');
    @rmdir($this->environmentPath);
});

it('runs the migrations without schema questions outside PostgreSQL', function (): void {
    if (onPostgres()) {
        $this->markTestSkipped('Covers the databases without schemas.');
    }

    $this->artisan('workflow:install')
        ->expectsOutputToContain('Workflow tables will be named like workflow_instances.')
        ->expectsConfirmation('Run the migrations now?', 'yes')
        ->assertSuccessful();

    expect(Schema::hasTable('workflow_definitions'))->toBeTrue()
        ->and(file_get_contents($this->environmentPath.'/.env'))->toBe("APP_NAME=Sample\nWORKFLOW_DB_SCHEMA=old\n");
});

it('leaves existing tables where they are and only offers the migrations', function (): void {
    Artisan::call('migrate', ['--force' => true]);

    $this->artisan('workflow:install')
        ->expectsOutputToContain('The workflow tables are already installed')
        ->expectsConfirmation('Run the migrations now?', 'no')
        ->assertSuccessful();
});

it('refuses a schema outside PostgreSQL', function (): void {
    if (onPostgres()) {
        $this->markTestSkipped('Covers the databases without schemas.');
    }

    config(['laravel-workflow.database_schema' => 'workflow']);

    expect(fn () => TablePrefix::fromConfig())
        ->toThrow(InvalidArgumentException::class, 'A workflow database schema is only supported on PostgreSQL.');
});

it('installs the tables in a new PostgreSQL schema and saves the choice in .env', function (): void {
    if (! onPostgres()) {
        $this->markTestSkipped('Schemas require PostgreSQL.');
    }

    $this->artisan('workflow:install')
        ->expectsChoice('Where should the workflow tables be created?', 'schema', [
            'schema' => 'A separate PostgreSQL schema',
            'default' => 'The default schema (public)',
        ])
        ->expectsQuestion('Schema name', INSTALL_SCHEMA)
        ->expectsConfirmation('Leave out the table prefix, so tables are named '.INSTALL_SCHEMA.'.instances?', 'yes')
        ->expectsConfirmation('Write them to .env now?', 'yes')
        ->expectsConfirmation('Run the migrations now?', 'yes')
        ->assertSuccessful();

    expect(Schema::hasTable(INSTALL_SCHEMA.'.definitions'))->toBeTrue()
        ->and(Schema::hasTable(INSTALL_SCHEMA.'.history'))->toBeTrue()
        ->and(Schema::hasTable('workflow_definitions'))->toBeFalse()
        ->and((new WorkflowDefinitionModel)->getTable())->toBe(INSTALL_SCHEMA.'.definitions')
        ->and(file_get_contents($this->environmentPath.'/.env'))
        ->toBe("APP_NAME=Sample\nWORKFLOW_DB_SCHEMA=".INSTALL_SCHEMA."\nWORKFLOW_TABLE_PREFIX=\n");

    // A whole workflow runs inside the schema: start, inbox, decision and history.
    app(CreateWorkflowDefinition::class)->execute('permit', 'Permit');
    $draft = app(CreateDraftVersion::class)->execute('permit');
    app(SaveDraftGraph::class)->execute($draft->id(), 0, designerGraph());
    app(PublishWorkflowVersion::class)->execute($draft->id());
    $instanceId = app(StartWorkflow::class)->execute('permit', 'application', '1001')->instance()->id();

    expect(app(TaskInbox::class)->openTasksFor('42'))->toHaveCount(1);

    $state = app(WorkflowExecutionService::class)->completeHumanTask($instanceId, 'approved', '42');

    expect($state->instance()->status()->value)->toBe('completed')
        ->and(app(TaskInbox::class)->openTasksFor('42'))->toBe([])
        ->and(DB::table(INSTALL_SCHEMA.'.history')->where('event_type', 'workflow.completed')->count())->toBe(1);
});

it('writes nothing when the lines are declined', function (): void {
    if (! onPostgres()) {
        $this->markTestSkipped('Schemas require PostgreSQL.');
    }

    $this->artisan('workflow:install')
        ->expectsChoice('Where should the workflow tables be created?', 'schema', [
            'schema' => 'A separate PostgreSQL schema',
            'default' => 'The default schema (public)',
        ])
        ->expectsQuestion('Schema name', INSTALL_SCHEMA)
        ->expectsConfirmation('Leave out the table prefix, so tables are named '.INSTALL_SCHEMA.'.instances?', 'no')
        ->expectsConfirmation('Write them to .env now?', 'no')
        ->assertFailed();

    expect(file_get_contents($this->environmentPath.'/.env'))->toBe("APP_NAME=Sample\nWORKFLOW_DB_SCHEMA=old\n")
        ->and(Schema::hasTable(INSTALL_SCHEMA.'.workflow_definitions'))->toBeFalse();
});
