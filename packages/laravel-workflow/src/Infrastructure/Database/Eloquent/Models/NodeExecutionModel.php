<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property-read int $id
 * @property-read string $public_id
 * @property-read int $workflow_instance_id
 * @property-read int $workflow_version_id
 * @property-read int $workflow_node_id
 * @property-read string $status
 * @property-read int|null $entered_via_transition_id
 * @property-read WorkflowInstanceModel|null $workflowInstance
 * @property array<string, mixed>|null $output
 * @property-read WorkflowNodeModel|null $workflowNode
 */
class NodeExecutionModel extends WorkflowModel
{
    protected $guarded = ['id'];

    protected function tableSuffix(): string
    {
        return 'node_executions';
    }

    /**
     * Get the model attribute casts.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'output' => 'array',
        ];
    }

    /**
     * @return BelongsTo<WorkflowInstanceModel, $this>
     */
    public function workflowInstance(): BelongsTo
    {
        return $this->belongsTo(
            WorkflowInstanceModel::class,
            'workflow_instance_id',
        );
    }

    /**
     * @return BelongsTo<WorkflowNodeModel, $this>
     */
    public function workflowNode(): BelongsTo
    {
        return $this->belongsTo(
            WorkflowNodeModel::class,
            'workflow_node_id',
        );
    }
}
