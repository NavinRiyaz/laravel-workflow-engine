<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Execution\Enums;

enum ExecutionTokenStatus: string
{
    case Created = 'created';
    case Ready = 'ready';
    case Running = 'running';
    case Waiting = 'waiting';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
