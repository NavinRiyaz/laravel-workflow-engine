<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property-read int $id
 * @property-read string $public_id
 * @property-read int $workflow_version_id
 * @property-read int $source_node_id
 * @property-read int $target_node_id
 * @property-read string $type
 * @property-read array<string, mixed> $configuration
 */
class WorkflowTransitionModel extends WorkflowModel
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
        return 'transitions';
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
     * @return BelongsTo<WorkflowNodeModel, $this>
     */
    public function sourceNode(): BelongsTo
    {
        return $this->belongsTo(
            WorkflowNodeModel::class,
            'source_node_id',
        );
    }

    /**
     * @return BelongsTo<WorkflowNodeModel, $this>
     */
    public function targetNode(): BelongsTo
    {
        return $this->belongsTo(
            WorkflowNodeModel::class,
            'target_node_id',
        );
    }
}
