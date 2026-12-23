<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Assignment;

use Illuminate\Support\Facades\DB;
use NavinPrakash\LaravelWorkflow\Application\Contracts\AssigneeResolver;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\UnresolvableAssignmentTarget;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Aggregates\WorkflowInstance;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\AssignmentTarget;

/**
 * Resolves "user" targets to themselves and "role" targets to the users the
 * configured members table links to that role (ADR-088).
 */
final readonly class TableAssigneeResolver implements AssigneeResolver
{
    public function __construct(
        private RoleTable $roles,
    ) {}

    public function resolve(AssignmentTarget $target, WorkflowInstance $instance): array
    {
        if ($target->type() === 'user') {
            return [$target->id()];
        }

        if ($target->type() !== 'role' || $this->roles->membersTable === null) {
            throw UnresolvableAssignmentTarget::forType($target->type());
        }

        return array_values(DB::table($this->roles->membersTable)
            ->where($this->roles->membersRoleColumn, $target->id())
            ->orderBy($this->roles->membersUserColumn)
            ->distinct()
            ->pluck($this->roles->membersUserColumn)
            ->map(fn (mixed $user): string => (string) $user)
            ->all());
    }
}
