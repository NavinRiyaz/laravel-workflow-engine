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

        // Editor layout, kept apart from the executable graph (ADR-079).
        Schema::create($prefix->value.'version_layouts', function (Blueprint $table) use ($prefix): void {
            $table->id();

            $table->foreignId('workflow_version_id')
                ->unique()
                ->constrained($prefix->value.'versions')
                ->restrictOnDelete();

            $table->json('layout');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        $prefix = new TablePrefix(
            (string) config('laravel-workflow.table_prefix', 'workflow_'),
        );

        Schema::dropIfExists($prefix->value.'version_layouts');
    }
};
