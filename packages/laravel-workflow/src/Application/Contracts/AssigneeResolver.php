<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Contracts;

use NavinPrakash\LaravelWorkflow\Domain\Execution\Aggregates\WorkflowInstance;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\AssignmentTarget;

/**
 * Resolves an assignment target, such as a role, to actor identifiers (ADR-074).
 *
 * Implemented by the host application.
 */
interface AssigneeResolver
{
    /**
     * @return list<string> Actor identifiers; empty when nobody matches.
     */
    public function resolve(AssignmentTarget $target, WorkflowInstance $instance): array;
}
