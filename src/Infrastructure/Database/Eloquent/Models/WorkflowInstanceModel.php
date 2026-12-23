<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property-read int $id
 * @property-read string $public_id
 * @property-read int $workflow_version_id
 * @property-read string $subject_type
 * @property-read string $subject_id
 * @property-read string|null $started_by
 * @property-read string $status
 * @property-read array<string, mixed> $context
 * @property-read int $context_version
 * @property-read int $execution_revision
 * @property-read WorkflowVersionModel|null $workflowVersion
 * @property-read \DateTimeImmutable|null $cancelled_at
 * @property-read string|null $cancelled_by
 * @property-read string|null $cancellation_reason
 */
class WorkflowInstanceModel extends WorkflowModel
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'context_version' => 'integer',
            'execution_revision' => 'integer',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    protected function tableSuffix(): string
    {
        return 'instances';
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
     * @return HasMany<NodeExecutionModel, $this>
     */
    public function nodeExecutions(): HasMany
    {
        return $this->hasMany(
            NodeExecutionModel::class,
            'workflow_instance_id',
        );
    }

    /**
     * @return HasMany<ExecutionTokenModel, $this>
     */
    public function executionTokens(): HasMany
    {
        return $this->hasMany(
            ExecutionTokenModel::class,
            'workflow_instance_id',
        );
    }
}
