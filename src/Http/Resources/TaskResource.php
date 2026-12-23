<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use NavinPrakash\LaravelWorkflow\Application\DTOs\OpenTask;

final class TaskResource extends JsonResource
{
    public function __construct(OpenTask $task)
    {
        parent::__construct($task);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var OpenTask $task */
        $task = $this->resource;

        return [
            'id' => $task->assignmentId()->toString(),
            'instance_id' => $task->workflowInstanceId()->toString(),
            'node_id' => $task->workflowNodeId()->toString(),
            'title' => $task->title(),
            'subject_type' => $task->subjectType(),
            'subject_id' => $task->subjectId(),
            'outcomes' => $task->outcomes(),
            'assigned_at' => $task->assignedAt()->format(DATE_ATOM),
            'on_behalf_of' => $task->onBehalfOf(),
            'due_at' => $task->dueAt()?->format(DATE_ATOM),
        ];
    }
}
