<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums;

/**
 * How many assignees must approve a human task (ADR-022, ADR-081).
 */
enum ApprovalStrategy: string
{
    case Any = 'any';
    case All = 'all';
    case Threshold = 'threshold';
}
