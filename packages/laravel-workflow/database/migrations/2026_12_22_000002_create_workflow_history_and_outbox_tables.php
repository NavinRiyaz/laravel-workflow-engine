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

        $instances = $prefix->value.'instances';
        $nodeExecutions = $prefix->value.'node_executions';

        // Append-only execution history (ADR-035).
        Schema::create($prefix->value.'history', function (Blueprint $table) use ($instances, $nodeExecutions): void {
            $table->id();
            $table->uuid('public_id')->unique();

            $table->foreignId('workflow_instance_id')
                ->constrained($instances)
                ->restrictOnDelete();

            $table->foreignId('node_execution_id')
                ->nullable()
                ->constrained($nodeExecutions)
                ->restrictOnDelete();

            $table->string('event_type', 50);
            $table->string('actor', 255)->nullable();
            $table->json('data');
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->nullable();

            $table->index(['workflow_instance_id', 'id'], 'w_history_instance_idx');
        });

        // Events waiting to be delivered after commit (ADR-034, ADR-066).
        Schema::create($prefix->value.'outbox', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('event_type', 50);
            $table->json('payload');
            $table->timestamp('occurred_at');
            $table->timestamp('dispatched_at')->nullable();
            // Set while a dispatcher delivers the message; retried once it passes.
            $table->timestamp('reserved_until')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['dispatched_at', 'id'], 'w_outbox_pending_idx');
        });
    }

    public function down(): void
    {
        $prefix = new TablePrefix(
            (string) config('laravel-workflow.table_prefix', 'workflow_'),
        );

        Schema::dropIfExists($prefix->value.'outbox');
        Schema::dropIfExists($prefix->value.'history');
    }
};
