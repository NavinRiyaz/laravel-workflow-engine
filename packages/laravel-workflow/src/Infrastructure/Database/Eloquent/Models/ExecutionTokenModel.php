<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property-read int $id
 * @property-read string $public_id
 * @property-read int $workflow_instance_id
 * @property-read int $workflow_version_id
 * @property-read int $current_workflow_node_id
 * @property-read string $status
 * @property-read WorkflowInstanceModel|null $workflowInstance
 * @property-read WorkflowNodeModel|null $currentWorkflowNode
 */
class ExecutionTokenModel extends WorkflowModel
{
    protected $guarded = ['id'];

    protected function tableSuffix(): string
    {
        return 'execution_tokens';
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
    public function currentWorkflowNode(): BelongsTo
    {
        return $this->belongsTo(
            WorkflowNodeModel::class,
            'current_workflow_node_id',
        );
    }
}
