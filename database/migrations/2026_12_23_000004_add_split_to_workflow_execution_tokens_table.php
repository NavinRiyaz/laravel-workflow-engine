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

        // The parallel split that started a branch token (ADR-084).
        Schema::table($prefix->value.'execution_tokens', function (Blueprint $table) use ($prefix): void {
            $table->unsignedBigInteger('split_node_execution_id')->nullable();

            $table->foreign('split_node_execution_id', 'w_tokens_split_execution_fk')
                ->references('id')
                ->on($prefix->value.'node_executions')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        $prefix = new TablePrefix(
            (string) config('laravel-workflow.table_prefix', 'workflow_'),
        );

        Schema::table($prefix->value.'execution_tokens', function (Blueprint $table): void {
            // SQLite identifies foreign keys by column; other databases by name.
            $table->dropForeign(
                Schema::getConnection()->getDriverName() === 'sqlite'
                    ? ['split_node_execution_id']
                    : 'w_tokens_split_execution_fk',
            );

            $table->dropColumn('split_node_execution_id');
        });
    }
};
