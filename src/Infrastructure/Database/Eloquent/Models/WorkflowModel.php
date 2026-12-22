<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models;

use Illuminate\Database\Eloquent\Model;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\TablePrefix;

/**
 * @property-read int $id
 * @property-read string $public_id
 * @property-read int $workflow_version_id
 * @property-read string $type
 * @property-read array<string, mixed> $configuration
 */
abstract class WorkflowModel extends Model
{
    public function getTable(): string
    {
        $prefix = new TablePrefix(
            (string) config('laravel-workflow.table_prefix', 'workflow_')
        );

        return $prefix->value.$this->tableSuffix();
    }

    abstract protected function tableSuffix(): string;
}
