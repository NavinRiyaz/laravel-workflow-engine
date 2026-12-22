<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\DTOs;

use NavinPrakash\LaravelWorkflow\Application\Exceptions\InvalidWorkflowLayout;

/**
 * Where the designer draws a version's nodes (ADR-079). Not business data.
 *
 * Shape: {"nodes": {"<node id>": {"x", "y"}}, "viewport": {"x", "y", "zoom"}}
 */
final readonly class WorkflowLayout
{
    /**
     * @param  array<string, array{x: float, y: float}>  $positions
     * @param  array{x: float, y: float, zoom: float}  $viewport
     */
    private function __construct(
        private array $positions,
        private array $viewport,
    ) {}

    public static function empty(): self
    {
        return new self([], ['x' => 0.0, 'y' => 0.0, 'zoom' => 1.0]);
    }

    /**
     * @param  array<array-key, mixed>  $data
     *
     * @throws InvalidWorkflowLayout
     */
    public static function fromArray(array $data): self
    {
        $nodes = $data['nodes'] ?? [];
        $viewport = $data['viewport'] ?? ['x' => 0, 'y' => 0, 'zoom' => 1];

        if (! is_array($nodes) || ! is_array($viewport)) {
            throw InvalidWorkflowLayout::because('The layout "nodes" and "viewport" must be objects.');
        }

        $positions = [];

        foreach ($nodes as $nodeId => $position) {
            if (! is_string($nodeId) || ! is_array($position)) {
                throw InvalidWorkflowLayout::because('Every node position must be an object keyed by node ID.');
            }

            $positions[$nodeId] = ['x' => self::number($position, 'x'), 'y' => self::number($position, 'y')];
        }

        $zoom = self::number($viewport, 'zoom');

        if ($zoom <= 0) {
            throw InvalidWorkflowLayout::because('The viewport zoom must be greater than zero.');
        }

        return new self($positions, ['x' => self::number($viewport, 'x'), 'y' => self::number($viewport, 'y'), 'zoom' => $zoom]);
    }

    /**
     * @return list<string>
     */
    public function nodeIds(): array
    {
        return array_map('strval', array_keys($this->positions));
    }

    /**
     * Keep only the positions of these nodes.
     *
     * @param  list<string>  $nodeIds
     */
    public function onlyNodes(array $nodeIds): self
    {
        return new self(array_intersect_key($this->positions, array_flip($nodeIds)), $this->viewport);
    }

    /**
     * Move positions to new node IDs, as a copied draft has (old ID => new ID).
     *
     * @param  array<string, string>  $newNodeIds
     */
    public function withNodeIds(array $newNodeIds): self
    {
        $positions = [];

        foreach ($this->positions as $nodeId => $position) {
            if (isset($newNodeIds[$nodeId])) {
                $positions[$newNodeIds[$nodeId]] = $position;
            }
        }

        return new self($positions, $this->viewport);
    }

    /**
     * @return array{nodes: array<string, array{x: float, y: float}>, viewport: array{x: float, y: float, zoom: float}}
     */
    public function toArray(): array
    {
        return ['nodes' => $this->positions, 'viewport' => $this->viewport];
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    private static function number(array $values, string $key): float
    {
        $value = $values[$key] ?? null;

        if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value)) {
            throw InvalidWorkflowLayout::because(sprintf('The layout value "%s" must be a finite number.', $key));
        }

        return (float) $value;
    }
}
