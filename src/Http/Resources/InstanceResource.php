<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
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
        $waitingNodeId = $instance->waitingNodeId();
        // The actor is the logged-in user's ID, as in the controllers (ADR-077).
        $actor = (string) $request->user()?->getAuthIdentifier();

        return [
            'id' => $instance->id()->toString(),
            'workflow_key' => $instance->workflowKey(),
            'version_number' => $instance->versionNumber(),
            'subject_type' => $instance->subjectType(),
            'subject_id' => $instance->subjectId(),
            'status' => $instance->status()->value,
            'waiting_task' => $waitingNodeId === null ? null : [
                'node_id' => $waitingNodeId->toString(),
                'title' => $instance->waitingTaskTitle(),
                'outcomes' => $instance->outcomes(),
                'assignees' => $instance->assignees(),
                'assigned_to_me' => $actor !== '' && in_array($actor, $instance->assignees(), true),
                'approvals' => $instance->approvals(),
                'on_behalf_of' => $instance->onBehalfOf()[$actor] ?? null,
                'delegated_by_me' => $actor !== '' && in_array($actor, $instance->onBehalfOf(), true),
            ],
            'started_at' => $instance->startedAt()->format(DATE_ATOM),
            'updated_at' => $instance->updatedAt()->format(DATE_ATOM),
        ];
    }
}
