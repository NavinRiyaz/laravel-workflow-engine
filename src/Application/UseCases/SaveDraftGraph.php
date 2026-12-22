<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\UseCases;

use DomainException;
use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\InvalidWorkflowGraph;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowVersionConcurrencyException;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowVersionNotDraft;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowVersionNotFound;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowNode;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities\WorkflowTransition;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowVersionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;

/**
 * Replace a draft's whole graph, as the designer saves it (ADR-077).
 *
 * Graph shape:
 * {"nodes": [{"id", "type", "configuration"}],
 *  "transitions": [{"id", "source", "target", "type", "configuration"}]}
 */
final readonly class SaveDraftGraph
{
    public function __construct(
        private WorkflowVersionRepository $workflowVersions,
    ) {}

    /**
     * @param  array<array-key, mixed>  $graph
     *
     * @throws InvalidWorkflowGraph
     * @throws WorkflowVersionConcurrencyException
     */
    public function execute(PublicId $versionId, int $revision, array $graph): WorkflowVersion
    {
        $version = $this->workflowVersions->findById($versionId)
            ?? throw WorkflowVersionNotFound::withId($versionId->toString());

        if ($version->status() !== WorkflowVersionStatus::Draft) {
            throw WorkflowVersionNotDraft::withId($versionId->toString());
        }

        // The client must have read the current revision, or it would
        // overwrite changes it has not seen.
        if ($version->revision() !== $revision) {
            throw WorkflowVersionConcurrencyException::forVersion($versionId->toString());
        }

        try {
            $version->replaceGraph(
                array_map($this->node(...), $this->list($graph, 'nodes')),
                array_map($this->transition(...), $this->list($graph, 'transitions')),
            );
        } catch (InvalidArgumentException|DomainException $exception) {
            throw InvalidWorkflowGraph::because($exception->getMessage(), $exception);
        }

        return $this->workflowVersions->save($version);
    }

    private function node(mixed $item): WorkflowNode
    {
        $item = $this->item($item, 'node');

        return new WorkflowNode(
            $this->id($item, 'id', 'node'),
            new NodeType($this->string($item, 'type', 'node')),
            $this->configuration($item, 'node'),
        );
    }

    private function transition(mixed $item): WorkflowTransition
    {
        $item = $this->item($item, 'transition');
        $type = $this->string($item, 'type', 'transition');

        return new WorkflowTransition(
            $this->id($item, 'id', 'transition'),
            $this->id($item, 'source', 'transition'),
            $this->id($item, 'target', 'transition'),
            TransitionType::tryFrom($type)
                ?? throw new InvalidArgumentException(sprintf('The transition type "%s" is not supported.', $type)),
            $this->configuration($item, 'transition'),
        );
    }

    /**
     * @param  array<array-key, mixed>  $graph
     * @return list<mixed>
     */
    private function list(array $graph, string $key): array
    {
        $items = $graph[$key] ?? [];

        if (! is_array($items) || ! array_is_list($items)) {
            throw new InvalidArgumentException(sprintf('The graph "%s" must be a list.', $key));
        }

        return $items;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function item(mixed $item, string $kind): array
    {
        if (! is_array($item)) {
            throw new InvalidArgumentException(sprintf('Every %s must be an object.', $kind));
        }

        return $item;
    }

    /**
     * @param  array<array-key, mixed>  $item
     */
    private function string(array $item, string $field, string $kind): string
    {
        if (! isset($item[$field]) || ! is_string($item[$field])) {
            throw new InvalidArgumentException(sprintf('Every %s needs a "%s" string.', $kind, $field));
        }

        return $item[$field];
    }

    /**
     * @param  array<array-key, mixed>  $item
     */
    private function id(array $item, string $field, string $kind): PublicId
    {
        return PublicId::fromString($this->string($item, $field, $kind));
    }

    /**
     * @param  array<array-key, mixed>  $item
     * @return array<array-key, mixed>
     */
    private function configuration(array $item, string $kind): array
    {
        $configuration = $item['configuration'] ?? [];

        if (! is_array($configuration)) {
            throw new InvalidArgumentException(sprintf('A %s configuration must be an object.', $kind));
        }

        return $configuration;
    }
}
