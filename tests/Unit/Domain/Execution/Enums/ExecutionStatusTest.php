<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\ExecutionTokenStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\NodeExecutionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowInstanceStatus;

it('defines the workflow instance lifecycle statuses', function (): void {
    expect(array_column(WorkflowInstanceStatus::cases(), 'value'))
        ->toBe([
            'pending',
            'running',
            'waiting',
            'returned',
            'completed',
            'failed',
            'cancelled',
        ]);
});

it('defines the execution token lifecycle statuses', function (): void {
    expect(array_column(ExecutionTokenStatus::cases(), 'value'))
        ->toBe([
            'created',
            'ready',
            'running',
            'waiting',
            'completed',
            'failed',
            'cancelled',
        ]);
});

it('defines the node execution lifecycle statuses', function (): void {
    expect(array_column(NodeExecutionStatus::cases(), 'value'))
        ->toBe([
            'pending',
            'running',
            'waiting',
            'returned',
            'completed',
            'failed',
            'cancelled',
        ]);
});
