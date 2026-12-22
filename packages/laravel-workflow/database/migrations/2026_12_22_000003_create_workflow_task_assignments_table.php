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

        // Snapshot of who each human task was assigned to (ADR-021, ADR-074).
        Schema::create($prefix->value.'task_assignments', function (Blueprint $table) use ($prefix): void {
            $table->id();
            $table->uuid('public_id')->unique();

            $table->foreignId('workflow_instance_id')
                ->constrained($prefix->value.'instances')
                ->restrictOnDelete();

            $table->foreignId('node_execution_id')
                ->constrained($prefix->value.'node_executions')
                ->restrictOnDelete();

            $table->string('assignee', 255);
            $table->string('target_type', 50);
            $table->string('target_id', 255);
            $table->string('status', 20);
            $table->timestamp('resolved_at');
            $table->timestamps();

            $table->unique(['node_execution_id', 'assignee'], 'w_task_assign_execution_assignee_uq');
            $table->index(['workflow_instance_id', 'id'], 'w_task_assign_instance_idx');
            // Matches the task inbox query: filter by assignee and status, order by id.
            $table->index(['assignee', 'status', 'id'], 'w_task_assign_inbox_idx');
        });
    }

    public function down(): void
    {
        $prefix = new TablePrefix(
            (string) config('laravel-workflow.table_prefix', 'workflow_'),
        );

        Schema::dropIfExists($prefix->value.'task_assignments');
    }
};
