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

        $definitionsTable = $prefix->value.'definitions';
        $versionsTable = $prefix->value.'versions';
        $nodesTable = $prefix->value.'nodes';
        $transitionsTable = $prefix->value.'transitions';

        Schema::create($definitionsTable, function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('status', 20)->default('active')->index();
            $table->timestamps();
        });

        Schema::create($versionsTable, function (Blueprint $table) use ($definitionsTable): void {
            $table->id();
            $table->uuid('public_id')->unique();

            $table->foreignId('workflow_definition_id')
                ->constrained($definitionsTable)
                ->restrictOnDelete();

            $table->string('status', 20)->default('draft');
            $table->timestamps();

            $table->index(['workflow_definition_id', 'status']);
        });

        Schema::create($nodesTable, function (Blueprint $table) use ($versionsTable): void {
            $table->id();
            $table->uuid('public_id')->unique();

            $table->foreignId('workflow_version_id')
                ->constrained($versionsTable)
                ->restrictOnDelete();

            $table->string('type', 100);
            $table->json('configuration');
            $table->timestamps();

            $table->unique(['workflow_version_id', 'id']);
            $table->index(['workflow_version_id', 'type']);
        });

        Schema::create($transitionsTable, function (Blueprint $table) use ($nodesTable, $versionsTable, $transitionsTable): void {
            $table->id();
            $table->uuid('public_id')->unique();

            $table->foreignId('workflow_version_id')
                ->constrained($versionsTable)
                ->restrictOnDelete();

            $table->unsignedBigInteger('source_node_id');
            $table->unsignedBigInteger('target_node_id');

            $table->string('type', 20);
            $table->json('configuration');
            $table->timestamps();

            $table->foreign(
                ['workflow_version_id', 'source_node_id'],
                $transitionsTable.'_source_node_foreign',
            )->references(['workflow_version_id', 'id'])
                ->on($nodesTable)
                ->restrictOnDelete();

            $table->foreign(
                ['workflow_version_id', 'target_node_id'],
                $transitionsTable.'_target_node_foreign',
            )->references(['workflow_version_id', 'id'])
                ->on($nodesTable)
                ->restrictOnDelete();

            $table->index(['workflow_version_id', 'type']);
        });
    }

    public function down(): void
    {
        $prefix = new TablePrefix(
            (string) config('laravel-workflow.table_prefix', 'workflow_')
        );

        Schema::dropIfExists($prefix->value.'transitions');
        Schema::dropIfExists($prefix->value.'nodes');
        Schema::dropIfExists($prefix->value.'versions');
        Schema::dropIfExists($prefix->value.'definitions');
    }
};
