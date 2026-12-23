<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use NavinPrakash\LaravelWorkflow\Application\DTOs\WaitingTaskView;
use NavinPrakash\LaravelWorkflow\Application\DTOs\WorkflowInstanceView;

final class InstanceResource extends JsonResource
{
    public function __construct(WorkflowInstanceView $instance)
    {
        parent::__construct($instance);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var WorkflowInstanceView $instance */
        $instance = $this->resource;
        // The actor is the logged-in user's ID, as in the controllers (ADR-077).
        $actor = (string) $request->user()?->getAuthIdentifier();

        return [
            'id' => $instance->id()->toString(),
            'workflow_key' => $instance->workflowKey(),
            'version_number' => $instance->versionNumber(),
            'subject_type' => $instance->subjectType(),
            'subject_id' => $instance->subjectId(),
            'status' => $instance->status()->value,
            'waiting_tasks' => array_map(fn (WaitingTaskView $task): array => [
                'node_id' => $task->nodeId->toString(),
                'title' => $task->title,
                'outcomes' => $task->outcomes,
                'assignees' => $task->assignees,
                'assigned_to_me' => $actor !== '' && in_array($actor, $task->assignees, true),
                'approvals' => $task->approvals,
                'on_behalf_of' => $task->onBehalfOf[$actor] ?? null,
                'delegated_by_me' => $actor !== '' && in_array($actor, $task->onBehalfOf, true),
                'due_at' => $task->dueAt?->format(DATE_ATOM),
            ], $instance->waitingTasks()),
            'started_at' => $instance->startedAt()->format(DATE_ATOM),
            'updated_at' => $instance->updatedAt()->format(DATE_ATOM),
        ];
    }
}
