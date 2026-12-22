<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\TaskInbox;
use NavinPrakash\LaravelWorkflow\Application\DTOs\OpenTask;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\TaskAssignmentStatus;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\NodeExecutionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\TaskAssignmentModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowInstanceModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowNodeModel;

final readonly class EloquentTaskInbox implements TaskInbox
{
    private const MAX_LIMIT = 200;

    public function openTasksFor(string $assignee, int $limit = 50, ?PublicId $after = null): array
    {
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException(sprintf(
                'The task inbox limit must be between 1 and %d.',
                self::MAX_LIMIT,
            ));
        }

        $assignments = (new TaskAssignmentModel)->getTable();
        $executions = (new NodeExecutionModel)->getTable();
        $nodes = (new WorkflowNodeModel)->getTable();
        $instances = (new WorkflowInstanceModel)->getTable();

        // One query for the whole page, so listing tasks never causes N+1 queries.
        $query = TaskAssignmentModel::query()
            ->join($executions, "{$executions}.id", '=', "{$assignments}.node_execution_id")
            ->join($nodes, "{$nodes}.id", '=', "{$executions}.workflow_node_id")
            ->join($instances, "{$instances}.id", '=', "{$assignments}.workflow_instance_id")
            ->where("{$assignments}.assignee", $assignee)
            ->where("{$assignments}.status", TaskAssignmentStatus::Active->value)
            ->orderBy("{$assignments}.id")
            ->limit($limit)
            ->select([
                "{$assignments}.public_id as assignment_public_id",
                "{$assignments}.resolved_at",
                "{$executions}.public_id as node_execution_public_id",
                "{$nodes}.public_id as node_public_id",
                "{$nodes}.configuration as node_configuration",
                "{$instances}.public_id as instance_public_id",
                "{$instances}.subject_type",
                "{$instances}.subject_id",
            ]);

        if ($after !== null) {
            $afterId = TaskAssignmentModel::query()
                ->where('public_id', $after->toString())
                ->value('id');

            // An unknown cursor would silently restart from the first page.
            if ($afterId === null) {
                throw new InvalidArgumentException('The task inbox cursor does not exist.');
            }

            $query->where("{$assignments}.id", '>', $afterId);
        }

        return array_values($query->toBase()->get()->map(fn (object $row): OpenTask => new OpenTask(
            assignmentId: PublicId::fromString((string) $row->assignment_public_id),
            workflowInstanceId: PublicId::fromString((string) $row->instance_public_id),
            nodeExecutionId: PublicId::fromString((string) $row->node_execution_public_id),
            workflowNodeId: PublicId::fromString((string) $row->node_public_id),
            subjectType: (string) $row->subject_type,
            subjectId: (string) $row->subject_id,
            outcomes: $this->outcomes((string) $row->node_public_id, (string) $row->node_configuration),
            assignedAt: new DateTimeImmutable((string) $row->resolved_at, new DateTimeZone('UTC')),
        ))->all());
    }

    /**
     * @return list<string>
     */
    private function outcomes(string $nodeId, string $configuration): array
    {
        $decoded = json_decode($configuration, true, flags: JSON_THROW_ON_ERROR);

        return new WorkflowNode(
            PublicId::fromString($nodeId),
            NodeType::humanTask(),
            is_array($decoded) ? $decoded : [],
        )->outcomes();
    }
}
