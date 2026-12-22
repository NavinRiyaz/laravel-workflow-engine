<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;

/**
 * A version with its graph, in the shape SaveDraftGraph accepts.
 */
final class VersionResource extends JsonResource
{
    public function __construct(WorkflowVersion $version)
    {
        parent::__construct($version);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var WorkflowVersion $version */
        $version = $this->resource;

        $nodes = [];
        $transitions = [];

        foreach ($version->nodes() as $node) {
            $nodes[] = [
                'id' => $node->id()->toString(),
                'type' => $node->type()->value(),
                // An object even when empty, so clients never receive [].
                'configuration' => (object) $node->configuration(),
            ];
        }

        foreach ($version->transitions() as $transition) {
            $transitions[] = [
                'id' => $transition->id()->toString(),
                'source' => $transition->sourceNodeId()->toString(),
                'target' => $transition->targetNodeId()->toString(),
                'type' => $transition->type()->value,
                'configuration' => (object) $transition->configuration(),
            ];
        }

        return [
            'id' => $version->id()->toString(),
            'workflow_id' => $version->workflowDefinitionId()->toString(),
            'number' => $version->number(),
            'status' => $version->status()->value,
            'revision' => $version->revision(),
            'nodes' => $nodes,
            'transitions' => $transitions,
        ];
    }
}
