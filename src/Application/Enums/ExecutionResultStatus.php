<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Enums;

enum ExecutionResultStatus: string
{
    case Completed = 'completed';
    case Waiting = 'waiting';
}
