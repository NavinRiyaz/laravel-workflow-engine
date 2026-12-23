<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowInstanceReader;
use NavinPrakash\LaravelWorkflow\Application\DTOs\HistoryEntry;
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
     * Build views with one query for waiting tasks and one for assignees,
     * however many instances there are.
     *
     * @param  Collection<int, \stdClass>  $rows
     * @return list<WorkflowInstanceView>
     */
    private function views(Collection $rows): array
    {
        /** @var list<int> $instanceIds */
        $instanceIds = $rows->map(fn (\stdClass $row): int => (int) $row->id)->values()->all();
        $waitingTasks = $this->waitingTasks($instanceIds);
        [$assignees, $onBehalfOf] = $this->activeAssignees($instanceIds);
        $outcomes = $this->assignmentOutcomes(array_values(array_map(
            fn (array $waiting): int => $waiting['execution_id'],
            $waitingTasks,
        )));

        return array_values($rows->map(function (\stdClass $row) use ($waitingTasks, $assignees, $onBehalfOf, $outcomes): WorkflowInstanceView {
            $waiting = $waitingTasks[(int) $row->id] ?? null;
            $task = $waiting['node'] ?? null;

            return new WorkflowInstanceView(
                id: PublicId::fromString((string) $row->public_id),
                workflowKey: (string) $row->workflow_key,
                versionNumber: (int) $row->version_number,
                subjectType: (string) $row->subject_type,
                subjectId: (string) $row->subject_id,
                status: WorkflowInstanceStatus::from((string) $row->status),
                waitingNodeId: $task?->id(),
                waitingTaskTitle: $task?->title(),
                outcomes: $task?->outcomes() ?? [],
                assignees: $assignees[(int) $row->id] ?? [],
                approvals: $waiting === null ? null : $this->approvals($waiting['node'], $outcomes[$waiting['execution_id']] ?? []),
                onBehalfOf: $onBehalfOf[(int) $row->id] ?? [],
                startedAt: $this->utc((string) $row->created_at),
                updatedAt: $this->utc((string) $row->updated_at),
            );
        })->all());
    }

    /**
     * @param  list<int>  $instanceIds
     * @return array<int, array{node: WorkflowNode, execution_id: int}>
     */
    private function waitingTasks(array $instanceIds): array
    {
        $executions = (new NodeExecutionModel)->getTable();
        $nodes = (new WorkflowNodeModel)->getTable();

        $tasks = [];

        $rows = NodeExecutionModel::query()
            ->join($nodes, "{$nodes}.id", '=', "{$executions}.workflow_node_id")
            ->whereIn("{$executions}.workflow_instance_id", $instanceIds)
            ->where("{$executions}.status", NodeExecutionStatus::Waiting->value)
            ->where("{$nodes}.type", NodeType::humanTask()->value())
            ->toBase()
            ->get(["{$executions}.id as execution_id", "{$executions}.workflow_instance_id", "{$nodes}.public_id", "{$nodes}.configuration"]);

        foreach ($rows as $row) {
            $tasks[(int) $row->workflow_instance_id] = [
                'node' => new WorkflowNode(
                    PublicId::fromString((string) $row->public_id),
                    NodeType::humanTask(),
                    $this->decode((string) $row->configuration),
                ),
                'execution_id' => (int) $row->execution_id,
            ];
        }

        return $tasks;
    }

    /**
     * The outcome of every seat of each waiting task, null where the
     * assignee has not voted. Assignments that moved on hold no seat (ADR-082).
     *
     * @param  list<int>  $executionIds
     * @return array<int, list<?string>>
     */
    private function assignmentOutcomes(array $executionIds): array
    {
        $outcomes = [];

        $rows = TaskAssignmentModel::query()
            ->whereIn('node_execution_id', $executionIds)
            ->whereIn('status', [TaskAssignmentStatus::Active->value, TaskAssignmentStatus::Completed->value])
            ->toBase()
            ->get(['node_execution_id', 'outcome']);

        foreach ($rows as $row) {
            $outcomes[(int) $row->node_execution_id][] = $row->outcome === null ? null : (string) $row->outcome;
        }

        return $outcomes;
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
     * Active assignees per instance, and the assignee each active delegate acts for.
     *
     * @param  list<int>  $instanceIds
     * @return array{array<int, list<string>>, array<int, array<string, string>>}
     */
    private function activeAssignees(array $instanceIds): array
    {
        $assignees = [];
        $onBehalfOf = [];

        $rows = TaskAssignmentModel::query()
            ->whereIn('workflow_instance_id', $instanceIds)
            ->where('status', TaskAssignmentStatus::Active->value)
            ->orderBy('id')
            ->toBase()
            ->get(['workflow_instance_id', 'assignee', 'on_behalf_of']);

        foreach ($rows as $row) {
            $assignees[(int) $row->workflow_instance_id][] = (string) $row->assignee;

            if ($row->on_behalf_of !== null) {
                $onBehalfOf[(int) $row->workflow_instance_id][(string) $row->assignee] = (string) $row->on_behalf_of;
            }
        }

        return [$assignees, $onBehalfOf];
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
