<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowInstanceReader;
use NavinPrakash\LaravelWorkflow\Application\DTOs\HistoryEntry;
use NavinPrakash\LaravelWorkflow\Application\DTOs\WaitingTaskView;
use NavinPrakash\LaravelWorkflow\Application\DTOs\WorkflowInstanceView;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\NodeExecutionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\TaskAssignmentStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowEventType;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowInstanceStatus;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\NodeExecutionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\TaskAssignmentModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowDefinitionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowHistoryModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowInstanceModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowNodeModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowVersionModel;

final readonly class EloquentWorkflowInstanceReader implements WorkflowInstanceReader
{
    public function find(PublicId $instanceId): ?WorkflowInstanceView
    {
        $instances = (new WorkflowInstanceModel)->getTable();

        return $this->views(
            $this->instanceQuery()->where("{$instances}.public_id", $instanceId->toString())->get()
        )[0] ?? null;
    }

    public function forSubject(string $subjectType, string $subjectId): array
    {
        $instances = (new WorkflowInstanceModel)->getTable();

        return $this->views($this->instanceQuery()
            ->where("{$instances}.subject_type", $subjectType)
            ->where("{$instances}.subject_id", $subjectId)
            ->orderByDesc("{$instances}.id")
            ->get());
    }

    public function history(PublicId $instanceId): array
    {
        $history = (new WorkflowHistoryModel)->getTable();
        $instances = (new WorkflowInstanceModel)->getTable();
        $executions = (new NodeExecutionModel)->getTable();

        return array_values(WorkflowHistoryModel::query()
            ->join($instances, "{$instances}.id", '=', "{$history}.workflow_instance_id")
            ->leftJoin($executions, "{$executions}.id", '=', "{$history}.node_execution_id")
            ->where("{$instances}.public_id", $instanceId->toString())
            ->orderBy("{$history}.id")
            ->toBase()
            ->get([
                "{$history}.public_id",
                "{$history}.event_type",
                "{$history}.actor",
                "{$history}.data",
                "{$history}.occurred_at",
                "{$executions}.public_id as node_execution_public_id",
            ])
            ->map(fn (object $row): HistoryEntry => new HistoryEntry(
                id: PublicId::fromString((string) $row->public_id),
                type: WorkflowEventType::from((string) $row->event_type),
                nodeExecutionId: $row->node_execution_public_id === null
                    ? null
                    : PublicId::fromString((string) $row->node_execution_public_id),
                actor: $row->actor === null ? null : (string) $row->actor,
                data: $this->decode((string) $row->data),
                occurredAt: $this->utc((string) $row->occurred_at),
            ))->all());
    }

    /**
     * @return Builder
     */
    private function instanceQuery()
    {
        $instances = (new WorkflowInstanceModel)->getTable();
        $versions = (new WorkflowVersionModel)->getTable();
        $definitions = (new WorkflowDefinitionModel)->getTable();

        return WorkflowInstanceModel::query()
            ->join($versions, "{$versions}.id", '=', "{$instances}.workflow_version_id")
            ->join($definitions, "{$definitions}.id", '=', "{$versions}.workflow_definition_id")
            ->toBase()
            ->select([
                "{$instances}.id",
                "{$instances}.public_id",
                "{$instances}.subject_type",
                "{$instances}.subject_id",
                "{$instances}.status",
                "{$instances}.created_at",
                "{$instances}.updated_at",
                "{$versions}.number as version_number",
                "{$definitions}.key as workflow_key",
            ]);
    }

    /**
     * Build views with one query for waiting tasks and one for their
     * assignments, however many instances there are.
     *
     * @param  Collection<int, \stdClass>  $rows
     * @return list<WorkflowInstanceView>
     */
    private function views(Collection $rows): array
    {
        /** @var list<int> $instanceIds */
        $instanceIds = $rows->map(fn (\stdClass $row): int => (int) $row->id)->values()->all();
        $waitingTasks = $this->waitingTasks($instanceIds);

        return array_values($rows->map(fn (\stdClass $row): WorkflowInstanceView => new WorkflowInstanceView(
            id: PublicId::fromString((string) $row->public_id),
            workflowKey: (string) $row->workflow_key,
            versionNumber: (int) $row->version_number,
            subjectType: (string) $row->subject_type,
            subjectId: (string) $row->subject_id,
            status: $status = WorkflowInstanceStatus::from((string) $row->status),
            // A returned workflow's other branches cannot be decided until resubmission.
            waitingTasks: $status === WorkflowInstanceStatus::Waiting ? $waitingTasks[(int) $row->id] ?? [] : [],
            startedAt: $this->utc((string) $row->created_at),
            updatedAt: $this->utc((string) $row->updated_at),
        ))->all());
    }

    /**
     * Waiting human tasks per instance, in the order they were entered.
     *
     * @param  list<int>  $instanceIds
     * @return array<int, list<WaitingTaskView>>
     */
    private function waitingTasks(array $instanceIds): array
    {
        $executions = (new NodeExecutionModel)->getTable();
        $nodes = (new WorkflowNodeModel)->getTable();

        $rows = NodeExecutionModel::query()
            ->join($nodes, "{$nodes}.id", '=', "{$executions}.workflow_node_id")
            ->whereIn("{$executions}.workflow_instance_id", $instanceIds)
            ->where("{$executions}.status", NodeExecutionStatus::Waiting->value)
            ->where("{$nodes}.type", NodeType::humanTask()->value())
            ->orderBy("{$executions}.id")
            ->toBase()
            ->get(["{$executions}.id as execution_id", "{$executions}.workflow_instance_id", "{$executions}.due_at", "{$nodes}.public_id", "{$nodes}.configuration"]);

        $seats = $this->seats(array_values($rows->map(fn (\stdClass $row): int => (int) $row->execution_id)->all()));
        $tasks = [];

        foreach ($rows as $row) {
            $node = new WorkflowNode(
                PublicId::fromString((string) $row->public_id),
                NodeType::humanTask(),
                $this->decode((string) $row->configuration),
            );
            $taskSeats = $seats[(int) $row->execution_id] ?? [];
            $active = array_values(array_filter($taskSeats, fn (array $seat): bool => $seat['active']));

            $tasks[(int) $row->workflow_instance_id][] = new WaitingTaskView(
                nodeId: $node->id(),
                title: $node->title(),
                outcomes: $node->outcomes(),
                assignees: array_column($active, 'assignee'),
                approvals: $this->approvals($node, array_column($taskSeats, 'outcome')),
                onBehalfOf: array_filter(array_column($active, 'on_behalf_of', 'assignee'), fn (?string $original): bool => $original !== null),
                dueAt: $row->due_at === null ? null : $this->utc((string) $row->due_at),
            );
        }

        return $tasks;
    }

    /**
     * The seats of each waiting task: active ones and decided votes.
     * Assignments that moved on hold no seat (ADR-082).
     *
     * @param  list<int>  $executionIds
     * @return array<int, list<array{assignee: string, active: bool, outcome: ?string, on_behalf_of: ?string}>>
     */
    private function seats(array $executionIds): array
    {
        $seats = [];

        $rows = TaskAssignmentModel::query()
            ->whereIn('node_execution_id', $executionIds)
            ->whereIn('status', [TaskAssignmentStatus::Active->value, TaskAssignmentStatus::Completed->value])
            ->orderBy('id')
            ->toBase()
            ->get(['node_execution_id', 'assignee', 'status', 'outcome', 'on_behalf_of']);

        foreach ($rows as $row) {
            $seats[(int) $row->node_execution_id][] = [
                'assignee' => (string) $row->assignee,
                'active' => $row->status === TaskAssignmentStatus::Active->value,
                'outcome' => $row->outcome === null ? null : (string) $row->outcome,
                'on_behalf_of' => $row->on_behalf_of === null ? null : (string) $row->on_behalf_of,
            ];
        }

        return $seats;
    }

    /**
     * Approval progress of a multi-approval task (ADR-081).
     *
     * @param  list<?string>  $outcomes
     * @return array{required: int, received: int}|null
     */
    private function approvals(WorkflowNode $node, array $outcomes): ?array
    {
        $approval = $node->approval();

        if (! $approval->isMultiApproval()) {
            return null;
        }

        return [
            'required' => $approval->requiredApprovals(count($outcomes)),
            'received' => count(array_filter($outcomes, fn (?string $outcome): bool => $outcome === $approval->outcome())),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $json): array
    {
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        /** @var array<string, mixed> */
        return is_array($decoded) ? $decoded : [];
    }

    private function utc(string $timestamp): DateTimeImmutable
    {
        return new DateTimeImmutable($timestamp, new DateTimeZone('UTC'));
    }
}
