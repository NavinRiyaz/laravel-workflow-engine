<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Assignment;

use Illuminate\Support\Facades\DB;
use NavinPrakash\LaravelWorkflow\Application\Contracts\RoleDirectory;
use NavinPrakash\LaravelWorkflow\Application\DTOs\RoleOption;

/** Lists the roles from the table named in the "roles" config (ADR-088). */
final readonly class TableRoleDirectory implements RoleDirectory
{
    public function roles(): ?array
    {
        $table = RoleTable::fromConfig();

        if ($table === null) {
            return null;
        }

        return array_values(DB::table($table->table)
            ->orderBy($table->labelColumn)
            ->get([$table->idColumn.' as id', $table->labelColumn.' as label'])
            ->map(fn (object $row): RoleOption => new RoleOption((string) $row->id, (string) $row->label))
            ->all());
    }
}
