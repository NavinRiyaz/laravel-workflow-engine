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
            (string) config('laravel-workflow.table_prefix', 'workflow_')
        );

        Schema::table($prefix->value.'versions', function (Blueprint $table): void {
            $table->unsignedBigInteger('revision')->default(0);
        });
    }

    public function down(): void
    {
        $prefix = new TablePrefix(
            (string) config('laravel-workflow.table_prefix', 'workflow_')
        );

        Schema::table($prefix->value.'versions', function (Blueprint $table): void {
            $table->dropColumn('revision');
        });
    }
};
