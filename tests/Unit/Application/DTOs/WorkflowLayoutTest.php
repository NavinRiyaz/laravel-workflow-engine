<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Application\DTOs\WorkflowLayout;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\InvalidWorkflowLayout;

it('reads node positions and the viewport', function (): void {
    $layout = WorkflowLayout::fromArray([
        'nodes' => ['a' => ['x' => 10, 'y' => 20.5]],
        'viewport' => ['x' => -5, 'y' => 0, 'zoom' => 1.5],
    ]);

    expect($layout->toArray())->toBe([
        'nodes' => ['a' => ['x' => 10.0, 'y' => 20.5]],
        'viewport' => ['x' => -5.0, 'y' => 0.0, 'zoom' => 1.5],
    ])->and($layout->nodeIds())->toBe(['a']);
});

it('starts empty at the origin with no zoom', function (): void {
    expect(WorkflowLayout::empty()->toArray())->toBe([
        'nodes' => [],
        'viewport' => ['x' => 0.0, 'y' => 0.0, 'zoom' => 1.0],
    ]);
});

it('keeps only the positions of the given nodes', function (): void {
    $layout = WorkflowLayout::fromArray(['nodes' => ['a' => ['x' => 1, 'y' => 1], 'b' => ['x' => 2, 'y' => 2]]]);

    expect($layout->onlyNodes(['b', 'c'])->nodeIds())->toBe(['b']);
});

it('moves positions to new node identifiers and drops unmatched ones', function (): void {
    $layout = WorkflowLayout::fromArray(['nodes' => ['old-a' => ['x' => 1, 'y' => 2], 'old-b' => ['x' => 3, 'y' => 4]]]);

    expect($layout->withNodeIds(['old-a' => 'new-a'])->toArray()['nodes'])
        ->toBe(['new-a' => ['x' => 1.0, 'y' => 2.0]]);
});

it('rejects malformed layouts', function (array $layout): void {
    expect(fn () => WorkflowLayout::fromArray($layout))->toThrow(InvalidWorkflowLayout::class);
})->with([
    'nodes not an object' => [['nodes' => 'a']],
    'position not an object' => [['nodes' => ['a' => 5]]],
    'numeric node key' => [['nodes' => [['x' => 1, 'y' => 1]]]],
    'missing coordinate' => [['nodes' => ['a' => ['x' => 1]]]],
    'string coordinate' => [['nodes' => ['a' => ['x' => '1', 'y' => 1]]]],
    'infinite coordinate' => [['nodes' => ['a' => ['x' => INF, 'y' => 1]]]],
    'zero zoom' => [['viewport' => ['x' => 0, 'y' => 0, 'zoom' => 0]]],
    'missing zoom' => [['viewport' => ['x' => 0, 'y' => 0]]],
]);
