<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowDefinitionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowNodeModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowTransitionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowVersionModel;

it('creates workflow definitions and versions tables', function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    expect(Schema::hasTable('workflow_definitions'))->toBeTrue()
        ->and(Schema::hasTable('workflow_versions'))->toBeTrue();
});

it('creates the expected columns on both workflow tables', function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    expect(Schema::hasColumns('workflow_definitions', [
        'id',
        'public_id',
        'status',
        'created_at',
        'updated_at',
    ]))->toBeTrue()
        ->and(Schema::hasColumns('workflow_versions', [
            'id',
            'public_id',
            'workflow_definition_id',
            'status',
            'created_at',
            'updated_at',
        ]))->toBeTrue();
});

it('enforces unique public identifiers', function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    $publicId = '01900000-0000-7000-8000-000000000001';

    DB::table('workflow_definitions')->insert([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $publicId,
        'status' => 'active',
    ]);

    expect(fn () => DB::table('workflow_definitions')->insert([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => $publicId,
        'status' => 'active',
    ]))->toThrow(QueryException::class);
});

it('enforces workflow version foreign keys', function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    expect(fn () => DB::table('workflow_versions')->insert([
        'number' => testVersionNumber(),
        'public_id' => '01900000-0000-7000-8000-000000000002',
        'workflow_definition_id' => 999999,
        'status' => 'draft',
    ]))->toThrow(QueryException::class);
});

it('prevents deleting a definition that has workflow versions', function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    $definitionId = DB::table('workflow_definitions')->insertGetId([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => '01900000-0000-7000-8000-000000000003',
        'status' => 'active',
    ]);

    DB::table('workflow_versions')->insert([
        'number' => testVersionNumber(),
        'public_id' => '01900000-0000-7000-8000-000000000004',
        'workflow_definition_id' => $definitionId,
        'status' => 'draft',
    ]);

    expect(fn () => DB::table('workflow_definitions')
        ->where('id', $definitionId)
        ->delete())->toThrow(QueryException::class);
});

it('drops all workflow tables in the correct order during rollback', function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    expect(Schema::hasTable('workflow_definitions'))->toBeTrue()
        ->and(Schema::hasTable('workflow_versions'))->toBeTrue()
        ->and(Schema::hasTable('workflow_nodes'))->toBeTrue()
        ->and(Schema::hasTable('workflow_transitions'))->toBeTrue();

    Artisan::call('migrate:rollback', [
        '--force' => true,
        '--step' => 17,
    ]);

    expect(Schema::hasTable('workflow_version_layouts'))->toBeFalse()
        ->and(Schema::hasTable('workflow_task_assignments'))->toBeFalse()
        ->and(Schema::hasTable('workflow_outbox'))->toBeFalse()
        ->and(Schema::hasTable('workflow_history'))->toBeFalse()
        ->and(Schema::hasTable('workflow_transitions'))->toBeFalse()
        ->and(Schema::hasTable('workflow_nodes'))->toBeFalse()
        ->and(Schema::hasTable('workflow_versions'))->toBeFalse()
        ->and(Schema::hasTable('workflow_definitions'))->toBeFalse();
});

it('uses the configured table prefix for all workflow tables', function (): void {
    config()->set('laravel-workflow.table_prefix', 'iam_');

    Artisan::call('migrate:fresh', ['--force' => true]);

    expect(Schema::hasTable('iam_definitions'))->toBeTrue()
        ->and(Schema::hasTable('iam_versions'))->toBeTrue()
        ->and(Schema::hasTable('iam_nodes'))->toBeTrue()
        ->and(Schema::hasTable('iam_transitions'))->toBeTrue()
        ->and(Schema::hasTable('workflow_definitions'))->toBeFalse()
        ->and(Schema::hasTable('workflow_versions'))->toBeFalse()
        ->and(Schema::hasTable('workflow_nodes'))->toBeFalse()
        ->and(Schema::hasTable('workflow_transitions'))->toBeFalse()
        ->and(new WorkflowDefinitionModel()->getTable())->toBe('iam_definitions')
        ->and(new WorkflowVersionModel()->getTable())->toBe('iam_versions')
        ->and(new WorkflowNodeModel()->getTable())->toBe('iam_nodes')
        ->and(new WorkflowTransitionModel()->getTable())->toBe('iam_transitions');
});

it('creates workflow node and transition tables with expected columns', function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    expect(Schema::hasColumns('workflow_nodes', [
        'id',
        'public_id',
        'workflow_version_id',
        'type',
        'configuration',
        'created_at',
        'updated_at',
    ]))->toBeTrue()
        ->and(Schema::hasColumns('workflow_transitions', [
            'id',
            'public_id',
            'workflow_version_id',
            'source_node_id',
            'target_node_id',
            'type',
            'configuration',
            'created_at',
            'updated_at',
        ]))->toBeTrue();
});

it('prevents transitions from referencing nodes in another workflow version', function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    $definitionId = DB::table('workflow_definitions')->insertGetId([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => '01900000-0000-7000-8000-000000000010',
        'status' => 'active',
    ]);

    $firstVersionId = DB::table('workflow_versions')->insertGetId([
        'number' => testVersionNumber(),
        'public_id' => '01900000-0000-7000-8000-000000000011',
        'workflow_definition_id' => $definitionId,
        'status' => 'draft',
    ]);

    $secondVersionId = DB::table('workflow_versions')->insertGetId([
        'number' => testVersionNumber(),
        'public_id' => '01900000-0000-7000-8000-000000000012',
        'workflow_definition_id' => $definitionId,
        'status' => 'draft',
    ]);

    $sourceNodeId = DB::table('workflow_nodes')->insertGetId([
        'public_id' => '01900000-0000-7000-8000-000000000013',
        'workflow_version_id' => $firstVersionId,
        'type' => 'core.start',
        'configuration' => '{}',
    ]);

    $targetNodeId = DB::table('workflow_nodes')->insertGetId([
        'public_id' => '01900000-0000-7000-8000-000000000014',
        'workflow_version_id' => $secondVersionId,
        'type' => 'core.end',
        'configuration' => '{}',
    ]);

    expect(fn () => DB::table('workflow_transitions')->insert([
        'public_id' => '01900000-0000-7000-8000-000000000015',
        'workflow_version_id' => $firstVersionId,
        'source_node_id' => $sourceNodeId,
        'target_node_id' => $targetNodeId,
        'type' => 'exclusive',
        'configuration' => '{}',
    ]))->toThrow(QueryException::class);
});

it('prevents deleting a workflow version containing graph nodes', function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    $definitionId = DB::table('workflow_definitions')->insertGetId([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => '01900000-0000-7000-8000-000000000020',
        'status' => 'active',
    ]);

    $versionId = DB::table('workflow_versions')->insertGetId([
        'number' => testVersionNumber(),
        'public_id' => '01900000-0000-7000-8000-000000000021',
        'workflow_definition_id' => $definitionId,
        'status' => 'draft',
    ]);

    DB::table('workflow_nodes')->insert([
        'public_id' => '01900000-0000-7000-8000-000000000022',
        'workflow_version_id' => $versionId,
        'type' => 'core.start',
        'configuration' => '{}',
    ]);

    expect(fn () => DB::table('workflow_versions')
        ->where('id', $versionId)
        ->delete())->toThrow(QueryException::class);
});

it('prevents deleting a node referenced by a workflow transition', function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    $definitionId = DB::table('workflow_definitions')->insertGetId([
        'key' => testWorkflowKey(),
        'name' => 'Test workflow',
        'public_id' => (string) Str::uuid7(),
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $versionId = DB::table('workflow_versions')->insertGetId([
        'number' => testVersionNumber(),
        'public_id' => (string) Str::uuid7(),
        'workflow_definition_id' => $definitionId,
        'status' => 'draft',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $sourceNodeId = DB::table('workflow_nodes')->insertGetId([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $versionId,
        'type' => 'core.start',
        'configuration' => json_encode([]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $targetNodeId = DB::table('workflow_nodes')->insertGetId([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $versionId,
        'type' => 'core.end',
        'configuration' => json_encode([]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('workflow_transitions')->insert([
        'public_id' => (string) Str::uuid7(),
        'workflow_version_id' => $versionId,
        'source_node_id' => $sourceNodeId,
        'target_node_id' => $targetNodeId,
        'type' => 'exclusive',
        'configuration' => json_encode([]),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn () => DB::table('workflow_nodes')
        ->where('id', $sourceNodeId)
        ->delete())
        ->toThrow(QueryException::class);
});

it('rejects an invalid table prefix during migration', function (): void {
    config()->set('laravel-workflow.table_prefix', 'invalid-prefix');

    expect(fn () => Artisan::call('migrate:fresh', ['--force' => true]))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects an invalid table prefix when resolving an Eloquent model table', function (): void {
    config()->set('laravel-workflow.table_prefix', 'invalid-prefix');

    expect(fn () => new WorkflowDefinitionModel()->getTable())
        ->toThrow(InvalidArgumentException::class);
});

it('drops custom-prefixed workflow tables during rollback', function (): void {
    config()->set('laravel-workflow.table_prefix', 'iam_');

    Artisan::call('migrate:fresh', ['--force' => true]);

    expect(Schema::hasTable('iam_definitions'))->toBeTrue()
        ->and(Schema::hasTable('iam_versions'))->toBeTrue()
        ->and(Schema::hasTable('iam_nodes'))->toBeTrue()
        ->and(Schema::hasTable('iam_transitions'))->toBeTrue();

    Artisan::call('migrate:rollback', [
        '--force' => true,
        '--step' => 17,
    ]);

    expect(Schema::hasTable('iam_version_layouts'))->toBeFalse()
        ->and(Schema::hasTable('iam_task_assignments'))->toBeFalse()
        ->and(Schema::hasTable('iam_outbox'))->toBeFalse()
        ->and(Schema::hasTable('iam_history'))->toBeFalse()
        ->and(Schema::hasTable('iam_transitions'))->toBeFalse()
        ->and(Schema::hasTable('iam_nodes'))->toBeFalse()
        ->and(Schema::hasTable('iam_versions'))->toBeFalse()
        ->and(Schema::hasTable('iam_definitions'))->toBeFalse();
});

it('creates history and outbox tables with expected columns', function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    expect(Schema::hasColumns('workflow_history', [
        'id',
        'public_id',
        'workflow_instance_id',
        'node_execution_id',
        'event_type',
        'actor',
        'data',
        'occurred_at',
        'created_at',
    ]))->toBeTrue()
        ->and(Schema::hasColumns('workflow_outbox', [
            'id',
            'public_id',
            'event_type',
            'payload',
            'occurred_at',
            'dispatched_at',
            'reserved_until',
            'attempts',
            'last_error',
            'created_at',
        ]))->toBeTrue();
});

it('creates the task assignments table with expected columns', function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    expect(Schema::hasColumns('workflow_task_assignments', [
        'id',
        'public_id',
        'workflow_instance_id',
        'node_execution_id',
        'assignee',
        'target_type',
        'target_id',
        'status',
        'resolved_at',
        'created_at',
        'updated_at',
    ]))->toBeTrue();
});

it('links branch tokens to the parallel split that started them', function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    expect(Schema::hasColumn('workflow_execution_tokens', 'split_node_execution_id'))->toBeTrue();
});

it('gives existing workflows a key, a name and numbered versions', function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);
    // Roll back to just before the key and number migration.
    Artisan::call('migrate:rollback', ['--force' => true, '--step' => 7]);

    $first = DB::table('workflow_definitions')->insertGetId(['public_id' => (string) Str::uuid7(), 'status' => 'active']);
    $second = DB::table('workflow_definitions')->insertGetId(['public_id' => (string) Str::uuid7(), 'status' => 'active']);

    foreach ([$first, $first, $second] as $definitionId) {
        DB::table('workflow_versions')->insert([
            'public_id' => (string) Str::uuid7(),
            'workflow_definition_id' => $definitionId,
            'status' => 'draft',
        ]);
    }

    Artisan::call('migrate', ['--force' => true]);

    expect(DB::table('workflow_definitions')->orderBy('id')->get(['key', 'name'])->map(fn ($row) => (array) $row)->all())
        ->toBe([
            ['key' => "workflow_{$first}", 'name' => "Workflow {$first}"],
            ['key' => "workflow_{$second}", 'name' => "Workflow {$second}"],
        ])
        ->and(DB::table('workflow_versions')->orderBy('id')->pluck('number')->map(fn ($number): int => (int) $number)->all())
        ->toBe([1, 2, 1])
        ->and(fn () => DB::table('workflow_versions')->insert([
            'public_id' => (string) Str::uuid7(),
            'workflow_definition_id' => $first,
            'status' => 'draft',
            'number' => 2,
        ]))->toThrow(QueryException::class)
        ->and(fn () => DB::table('workflow_definitions')->insert([
            'public_id' => (string) Str::uuid7(),
            'status' => 'active',
            'name' => 'Copy',
            'key' => "workflow_{$first}",
        ]))->toThrow(QueryException::class);
});

it('creates the version layouts table with one layout per version', function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    expect(Schema::hasColumns('workflow_version_layouts', ['id', 'workflow_version_id', 'layout', 'created_at', 'updated_at']))
        ->toBeTrue();

    $definitionId = DB::table('workflow_definitions')->insertGetId(['public_id' => (string) Str::uuid7(), 'key' => 'layouts', 'name' => 'Layouts', 'status' => 'active']);
    $versionId = DB::table('workflow_versions')->insertGetId(['public_id' => (string) Str::uuid7(), 'workflow_definition_id' => $definitionId, 'number' => 1, 'status' => 'draft']);
    DB::table('workflow_version_layouts')->insert(['workflow_version_id' => $versionId, 'layout' => '{}']);

    expect(fn () => DB::table('workflow_version_layouts')->insert(['workflow_version_id' => $versionId, 'layout' => '{}']))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::table('workflow_versions')->where('id', $versionId)->delete())
        ->toThrow(QueryException::class);
});
