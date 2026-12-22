<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums;

enum WorkflowDefinitionStatus: string
{
    case Active = 'active';
    case Retired = 'retired';
}
