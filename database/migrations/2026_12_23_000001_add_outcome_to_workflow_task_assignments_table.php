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

        // The outcome each assignee chose, so votes are counted from the
        // assignment records (ADR-022, ADR-081).
        Schema::table($prefix->value.'task_assignments', function (Blueprint $table): void {
            $table->string('outcome', 100)->nullable()->after('status');
        });
    }

    public function down(): void
    {
        $prefix = new TablePrefix(
            (string) config('laravel-workflow.table_prefix', 'workflow_'),
        );

        Schema::table($prefix->value.'task_assignments', function (Blueprint $table): void {
            $table->dropColumn('outcome');
        });
    }
};
