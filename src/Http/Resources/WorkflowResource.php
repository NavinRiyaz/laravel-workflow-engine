<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowDefinition;

final class WorkflowResource extends JsonResource
{
    public function __construct(WorkflowDefinition $definition)
    {
        parent::__construct($definition);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var WorkflowDefinition $definition */
        $definition = $this->resource;

        return [
            'id' => $definition->id()->toString(),
            'key' => $definition->key(),
            'name' => $definition->name(),
            'status' => $definition->status()->value,
        ];
    }
}
