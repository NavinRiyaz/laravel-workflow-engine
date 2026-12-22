<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property-read int $id
 * @property-read string $public_id
 * @property-read int $workflow_definition_id
 * @property-read string $status
 * @property-read int $revision
 * @property-read int $number
 * @property-read WorkflowDefinitionModel|null $workflowDefinition
 */
class WorkflowVersionModel extends WorkflowModel
{
    protected $guarded = ['id'];

    protected function tableSuffix(): string
    {
        return 'versions';
    }

    /**
     * @return BelongsTo<WorkflowDefinitionModel, $this>
     */
    public function workflowDefinition(): BelongsTo
    {
        return $this->belongsTo(
            WorkflowDefinitionModel::class,
            'workflow_definition_id',
        );
    }

    /**
     * @return HasMany<WorkflowNodeModel, $this>
     */
    public function nodes(): HasMany
    {
        return $this->hasMany(
            WorkflowNodeModel::class,
            'workflow_version_id',
        );
    }

    /**
     * @return HasMany<WorkflowTransitionModel, $this>
     */
    public function transitions(): HasMany
    {
        return $this->hasMany(
            WorkflowTransitionModel::class,
            'workflow_version_id',
        );
    }
}
