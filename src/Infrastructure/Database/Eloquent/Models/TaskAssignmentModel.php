<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models;

use Carbon\CarbonImmutable;

/**
 * @property-read int $id
 * @property-read string $public_id
 * @property-read int $workflow_instance_id
 * @property-read int $node_execution_id
 * @property-read string $assignee
 * @property-read string $target_type
 * @property-read string $target_id
 * @property-read string $status
 * @property-read ?string $outcome
 * @property-read ?string $on_behalf_of
 * @property-read CarbonImmutable $resolved_at
 */
class TaskAssignmentModel extends WorkflowModel
{
    protected $guarded = ['id'];

    protected function tableSuffix(): string
    {
        return 'task_assignments';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'resolved_at' => 'immutable_datetime',
        ];
    }
}
