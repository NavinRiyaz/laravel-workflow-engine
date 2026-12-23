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

        // The original assignee a delegate acts for (ADR-025, ADR-082).
        Schema::table($prefix->value.'task_assignments', function (Blueprint $table): void {
            $table->string('on_behalf_of', 255)->nullable()->after('outcome');
        });
    }

    public function down(): void
    {
        $prefix = new TablePrefix(
            (string) config('laravel-workflow.table_prefix', 'workflow_'),
        );

        Schema::table($prefix->value.'task_assignments', function (Blueprint $table): void {
            $table->dropColumn('on_behalf_of');
        });
    }
};
