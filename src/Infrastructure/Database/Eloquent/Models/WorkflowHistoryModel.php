<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models;

use Carbon\CarbonImmutable;

/**
 * Append-only: rows are inserted and never updated or deleted (ADR-035).
 *
 * @property-read int $id
 * @property-read string $public_id
 * @property-read int $workflow_instance_id
 * @property-read int|null $node_execution_id
 * @property-read string $event_type
 * @property-read string|null $actor
 * @property-read array<string, mixed> $data
 * @property-read CarbonImmutable $occurred_at
 */
class WorkflowHistoryModel extends WorkflowModel
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function tableSuffix(): string
    {
        return 'history';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'data' => 'array',
            'occurred_at' => 'immutable_datetime',
        ];
    }
}
