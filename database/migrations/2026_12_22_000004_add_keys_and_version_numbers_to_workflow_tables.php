<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\TablePrefix;

return new class extends Migration
{
    public function up(): void
    {
        $prefix = new TablePrefix(
            (string) config('laravel-workflow.table_prefix', 'workflow_'),
        );

        $definitions = $prefix->value.'definitions';
        $versions = $prefix->value.'versions';

        // Workflow keys, names and version numbers (ADR-077). The columns
        // start nullable so rows stored before this migration can be filled in.
        Schema::table($definitions, function (Blueprint $table): void {
            $table->string('key', 100)->nullable();
            $table->string('name')->nullable();
        });

        Schema::table($versions, function (Blueprint $table): void {
            $table->unsignedInteger('number')->nullable();
        });

        DB::table($definitions)->orderBy('id')->each(function (object $definition) use ($definitions, $versions): void {
            DB::table($definitions)->where('id', $definition->id)->update([
                'key' => 'workflow_'.$definition->id,
                'name' => 'Workflow '.$definition->id,
            ]);

            $number = 0;

            foreach (DB::table($versions)->where('workflow_definition_id', $definition->id)->orderBy('id')->pluck('id') as $versionId) {
                DB::table($versions)->where('id', $versionId)->update(['number' => ++$number]);
            }
        });

        Schema::table($definitions, function (Blueprint $table): void {
            $table->string('key', 100)->nullable(false)->change();
            $table->string('name')->nullable(false)->change();
            $table->unique('key', 'w_definitions_key_unique');
        });

        Schema::table($versions, function (Blueprint $table): void {
            $table->unsignedInteger('number')->nullable(false)->change();
            $table->unique(['workflow_definition_id', 'number'], 'w_versions_definition_number_unique');
        });
    }

    public function down(): void
    {
        $prefix = new TablePrefix(
            (string) config('laravel-workflow.table_prefix', 'workflow_'),
        );

        Schema::table($prefix->value.'versions', function (Blueprint $table): void {
            $table->dropUnique('w_versions_definition_number_unique');
            $table->dropColumn('number');
        });

        Schema::table($prefix->value.'definitions', function (Blueprint $table): void {
            $table->dropUnique('w_definitions_key_unique');
            $table->dropColumn(['key', 'name']);
        });
    }
};
