<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums;

enum JoinPolicy: string
{
    case All = 'all';
    case Any = 'any';
    case Threshold = 'threshold';
}
