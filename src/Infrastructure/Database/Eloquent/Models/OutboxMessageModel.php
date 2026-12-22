<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models;

use Carbon\CarbonImmutable;

/**
 * @property-read int $id
 * @property-read string $public_id
 * @property-read string $event_type
 * @property-read array<string, mixed> $payload
 * @property-read CarbonImmutable $occurred_at
 * @property-read CarbonImmutable|null $dispatched_at
 * @property-read CarbonImmutable|null $reserved_until
 * @property-read int $attempts
 * @property-read string|null $last_error
 */
class OutboxMessageModel extends WorkflowModel
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function tableSuffix(): string
    {
        return 'outbox';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'occurred_at' => 'immutable_datetime',
            'dispatched_at' => 'immutable_datetime',
            'reserved_until' => 'immutable_datetime',
        ];
    }
}
