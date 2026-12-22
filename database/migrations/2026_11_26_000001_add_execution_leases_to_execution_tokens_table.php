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

        $tableName = $prefix->value.'execution_tokens';

        Schema::table($tableName, function (Blueprint $table): void {
            $table->uuid('claim_id')->nullable();

            $table->timestamp('claimed_at')->nullable();

            $table->timestamp('heartbeat_at')->nullable();

            $table->timestamp('lease_expires_at')->nullable();

            $table->unsignedInteger('attempt_count')->default(0);

            $table->index(
                ['status', 'lease_expires_at'],
                'w_token_status_lease_idx',
            );
        });
    }

    public function down(): void
    {
        $prefix = new TablePrefix(
            (string) config('laravel-workflow.table_prefix', 'workflow_'),
        );

        $tableName = $prefix->value.'execution_tokens';

        Schema::table($tableName, function (Blueprint $table): void {
            $table->dropIndex('w_token_status_lease_idx');

            $table->dropColumn([
                'claim_id',
                'claimed_at',
                'heartbeat_at',
                'lease_expires_at',
                'attempt_count',
            ]);
        });
    }
};
