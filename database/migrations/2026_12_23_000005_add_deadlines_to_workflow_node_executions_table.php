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

        // Human task deadlines and the reminders recorded for them (ADR-086).
        Schema::table($prefix->value.'node_executions', function (Blueprint $table): void {
            $table->timestamp('due_at')->nullable();
            $table->timestamp('remind_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('overdue_at')->nullable();

            // workflow:check-deadlines looks for waiting tasks by these times.
            $table->index(['status', 'remind_at'], 'w_node_exec_status_remind_idx');
            $table->index(['status', 'due_at'], 'w_node_exec_status_due_idx');
        });
    }

    public function down(): void
    {
        $prefix = new TablePrefix(
            (string) config('laravel-workflow.table_prefix', 'workflow_'),
        );

        Schema::table($prefix->value.'node_executions', function (Blueprint $table): void {
            $table->dropIndex('w_node_exec_status_remind_idx');
            $table->dropIndex('w_node_exec_status_due_idx');
            $table->dropColumn(['due_at', 'remind_at', 'reminded_at', 'overdue_at']);
        });
    }
};
