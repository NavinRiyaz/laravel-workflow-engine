<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkflowNodeModel extends WorkflowModel
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'configuration' => 'array',
        ];
    }

    protected function tableSuffix(): string
    {
        return 'nodes';
    }

    /**
     * @return BelongsTo<WorkflowVersionModel, $this>
     */
    public function workflowVersion(): BelongsTo
    {
        return $this->belongsTo(
            WorkflowVersionModel::class,
            'workflow_version_id',
        );
    }

    /**
     * @return HasMany<WorkflowTransitionModel, $this>
     */
    public function outgoingTransitions(): HasMany
    {
        return $this->hasMany(
            WorkflowTransitionModel::class,
            'source_node_id',
        );
    }

    /**
     * @return HasMany<WorkflowTransitionModel, $this>
     */
    public function incomingTransitions(): HasMany
    {
        return $this->hasMany(
            WorkflowTransitionModel::class,
            'target_node_id',
        );
    }
}
