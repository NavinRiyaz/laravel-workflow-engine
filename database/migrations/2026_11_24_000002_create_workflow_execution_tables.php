<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\TablePrefix;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = new TablePrefix(
            (string) config('laravel-workflow.table_prefix', 'workflow_'),
        );

        $versions = $prefix->value.'versions';
        $nodes = $prefix->value.'nodes';
        $instances = $prefix->value.'instances';
        $nodeExecutions = $prefix->value.'node_executions';
        $tokens = $prefix->value.'execution_tokens';

        Schema::create($instances, function (Blueprint $table) use ($versions): void {
            $table->id();
            $table->uuid('public_id')->unique();

            $table->foreignId('workflow_version_id')
                ->constrained($versions)
                ->restrictOnDelete();

            $table->string('subject_type', 255);
            $table->string('subject_id', 191);

            $table->string('status', 20)->default('pending')->index();

            $table->json('context');
            $table->unsignedBigInteger('context_version')->default(0);

            $table->timestamps();

            // Required by composite foreign keys in execution tables.
            $table->unique(
                ['id', 'workflow_version_id'],
                'w_inst_id_version_unique',
            );

            $table->index(
                ['workflow_version_id', 'status'],
                'w_inst_version_status_index',
            );

            $table->index(
                ['subject_type', 'subject_id'],
                'w_inst_subject_index',
            );
        });

        Schema::create($nodeExecutions, function (Blueprint $table) use (
            $instances,
            $nodes,
        ): void {
            $table->id();
            $table->uuid('public_id')->unique();

            $table->unsignedBigInteger('workflow_instance_id');
            $table->unsignedBigInteger('workflow_version_id');
            $table->unsignedBigInteger('workflow_node_id');

            $table->string('status', 20)->default('pending')->index();

            $table->timestamps();

            $table->foreign(
                ['workflow_instance_id', 'workflow_version_id'],
                'w_node_exec_instance_version_fk',
            )->references(['id', 'workflow_version_id'])
                ->on($instances)
                ->restrictOnDelete();

            $table->foreign(
                ['workflow_version_id', 'workflow_node_id'],
                'w_node_exec_node_version_fk',
            )->references(['workflow_version_id', 'id'])
                ->on($nodes)
                ->restrictOnDelete();

            $table->index(
                ['workflow_instance_id', 'status'],
                'w_node_exec_instance_status_idx',
            );

            $table->index(
                ['workflow_instance_id', 'workflow_node_id'],
                'w_node_exec_instance_node_idx',
            );
        });

        Schema::create($tokens, function (Blueprint $table) use (
            $instances,
            $nodes,
        ): void {
            $table->id();
            $table->uuid('public_id')->unique();

            $table->unsignedBigInteger('workflow_instance_id');
            $table->unsignedBigInteger('workflow_version_id');
            $table->unsignedBigInteger('current_workflow_node_id');

            $table->string('status', 20)->default('created')->index();

            $table->timestamps();

            $table->foreign(
                ['workflow_instance_id', 'workflow_version_id'],
                'w_token_instance_version_fk',
            )->references(['id', 'workflow_version_id'])
                ->on($instances)
                ->restrictOnDelete();

            $table->foreign(
                ['workflow_version_id', 'current_workflow_node_id'],
                'w_token_node_version_fk',
            )->references(['workflow_version_id', 'id'])
                ->on($nodes)
                ->restrictOnDelete();

            $table->index(
                ['workflow_instance_id', 'status'],
                'w_token_instance_status_idx',
            );
        });
    }

    public function down(): void
    {
        $prefix = new TablePrefix(
            (string) config('laravel-workflow.table_prefix', 'workflow_'),
        );

        Schema::dropIfExists($prefix->value.'execution_tokens');
        Schema::dropIfExists($prefix->value.'node_executions');
        Schema::dropIfExists($prefix->value.'instances');
    }
};
