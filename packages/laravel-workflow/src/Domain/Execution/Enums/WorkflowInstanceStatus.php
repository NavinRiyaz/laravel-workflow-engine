<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Execution\Enums;

enum WorkflowInstanceStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Waiting = 'waiting';
    case Returned = 'returned';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
