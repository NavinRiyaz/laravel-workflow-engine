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

        $transitions = $prefix->value.'transitions';

        // The transition followed to reach each node execution (ADR-071).
        Schema::table($prefix->value.'node_executions', function (Blueprint $table) use ($transitions): void {
            $table->unsignedBigInteger('entered_via_transition_id')->nullable();

            $table->foreign('entered_via_transition_id', 'w_node_exec_via_transition_fk')
                ->references('id')
                ->on($transitions)
                ->restrictOnDelete();

            $table->index(
                ['workflow_instance_id', 'entered_via_transition_id'],
                'w_node_exec_instance_via_idx',
            );
        });
    }

    public function down(): void
    {
        $prefix = new TablePrefix(
            (string) config('laravel-workflow.table_prefix', 'workflow_'),
        );

        Schema::table($prefix->value.'node_executions', function (Blueprint $table): void {
            // SQLite identifies foreign keys by column; other databases by name.
            $table->dropForeign(
                Schema::getConnection()->getDriverName() === 'sqlite'
                    ? ['entered_via_transition_id']
                    : 'w_node_exec_via_transition_fk',
            );

            $table->dropIndex('w_node_exec_instance_via_idx');
            $table->dropColumn('entered_via_transition_id');
        });
    }
};
