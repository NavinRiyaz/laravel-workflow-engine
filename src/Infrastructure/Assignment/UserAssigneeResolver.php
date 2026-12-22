<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Assignment;

use NavinPrakash\LaravelWorkflow\Application\Contracts\AssigneeResolver;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\UnresolvableAssignmentTarget;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Aggregates\WorkflowInstance;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\AssignmentTarget;

/**
 * Default resolver: a "user" target's id is the actor identifier.
 * Every other target type needs a resolver from the host.
 */
final readonly class UserAssigneeResolver implements AssigneeResolver
{
    public function resolve(AssignmentTarget $target, WorkflowInstance $instance): array
    {
        if ($target->type() !== 'user') {
            throw UnresolvableAssignmentTarget::forType($target->type());
        }

        return [$target->id()];
    }
}
