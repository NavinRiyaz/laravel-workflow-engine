<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Contracts;

use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionInput;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionResult;

/**
 * Implements one registered workflow action (ADR-065).
 *
 * A handler may run again after an expired claim is recovered,
 * so its side effects must be safe to repeat.
 */
interface ActionHandler
{
    public function handle(ExecutionInput $input): ExecutionResult;
}
