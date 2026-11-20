<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Services;

use JsonException;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\WorkflowConfiguration;

final class GraphFingerprint
{
    /**
     * Generate a deterministic SHA-256 fingerprint for a workflow graph.
     *
     * Node and transition insertion order does not affect the fingerprint.
     * Configuration list ordering remains significant.
     *
     * @throws JsonException When the graph cannot be encoded as JSON.
     */
    public function generate(WorkflowVersion $version): string
    {
        $nodes = [];

        foreach ($version->nodes() as $node) {
            $nodes[] = [
                'id' => $node->id()->toString(),
                'type' => $node->type()->value(),
                'configuration' => $node->configuration() === []
                ? '{}' : new WorkflowConfiguration($node->configuration())->toCanonicalJson(),
            ];
        }

        usort(
            $nodes,
            static fn (array $left, array $right): int => $left['id'] <=> $right['id'],
        );

        $transitions = [];

        foreach ($version->transitions() as $transition) {
            $transitions[] = [
                'id' => $transition->id()->toString(),
                'source' => $transition->sourceNodeId()->toString(),
                'target' => $transition->targetNodeId()->toString(),
                'type' => $transition->type()->value,
                'configuration' => $transition->configuration() === []
                    ? '{}'
                    : new WorkflowConfiguration(
                        $transition->configuration()
                    )->toCanonicalJson(),
            ];
        }

        usort(
            $transitions,
            static fn (array $left, array $right): int => $left['id'] <=> $right['id'],
        );

        $payload = json_encode(
            [
                'nodes' => $nodes,
                'transitions' => $transitions,
            ],
            JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
        );

        return hash('sha256', $payload);
    }
}
