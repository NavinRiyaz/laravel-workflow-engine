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

        // Who started the workflow, for separation-of-duties rules (ADR-083).
        Schema::table($prefix->value.'instances', function (Blueprint $table): void {
            $table->string('started_by', 255)->nullable()->after('subject_id');
        });
    }

    public function down(): void
    {
        $prefix = new TablePrefix(
            (string) config('laravel-workflow.table_prefix', 'workflow_'),
        );

        Schema::table($prefix->value.'instances', function (Blueprint $table): void {
            $table->dropColumn('started_by');
        });
    }
};
