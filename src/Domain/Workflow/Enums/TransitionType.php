<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums;

enum TransitionType: string
{
    case Exclusive = 'exclusive';
    case Inclusive = 'inclusive';
    case Parallel = 'parallel';
    case Fallback = 'default';
}
