<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property-read int $id
 * @property-read string $public_id
 * @property-read string $key
 * @property-read string $name
 * @property string $status
 */
class WorkflowDefinitionModel extends WorkflowModel
{
    protected $guarded = ['id'];

    protected function tableSuffix(): string
    {
        return 'definitions';
    }

    /**
     * @return HasMany<WorkflowVersionModel, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(
            WorkflowVersionModel::class,
            'workflow_definition_id',
        );
    }
}
