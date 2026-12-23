<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\TablePrefix;

/**
 * Creates the configured PostgreSQL schema before the first table (ADR-087).
 * Dated before every other package migration so a fresh install creates it
 * first; on an existing install it runs later and changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        $schema = TablePrefix::fromConfig()->schema;

        if ($schema === null) {
            return;
        }

        // The name is validated by TablePrefix: letters, digits and underscores only.
        Schema::getConnection()->statement(sprintf('CREATE SCHEMA IF NOT EXISTS "%s"', $schema));
    }

    public function down(): void
    {
        // The schema is left in place: it may hold other tables, and the
        // other package migrations already drop their own tables.
    }
};
