<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\WorkflowConfiguration;

it('stores valid workflow configuration', function (): void {
    $values = [
        'approval_mode' => 'all',
        'minimum_approvals' => 2,
        'enabled' => true,
        'metadata' => [
            'description' => 'Initial review',
        ],
    ];

    $configuration = new WorkflowConfiguration($values);

    expect($configuration->toArray())->toBe($values);
});

it('accepts empty configuration', function (): void {
    expect(new WorkflowConfiguration([])->toArray())->toBe([]);
});

it('rejects numeric top-level keys', function (): void {
    new WorkflowConfiguration(['invalid']);
})->throws(InvalidArgumentException::class);

it('rejects objects', function (): void {
    new WorkflowConfiguration([
        'handler' => new stdClass,
    ]);
})->throws(InvalidArgumentException::class);

it('rejects closures', function (): void {
    new WorkflowConfiguration([
        'handler' => fn (): bool => true,
    ]);
})->throws(InvalidArgumentException::class);

it('rejects resources', function (): void {
    $resource = fopen('php://memory', 'r');

    try {
        new WorkflowConfiguration([
            'resource' => $resource,
        ]);
    } finally {
        fclose($resource);
    }
})->throws(InvalidArgumentException::class);

it('rejects non-finite floating point values', function (): void {
    new WorkflowConfiguration([
        'value' => INF,
    ]);
})->throws(InvalidArgumentException::class);

it('preserves list ordering', function (): void {
    $configuration = new WorkflowConfiguration([
        'steps' => ['first', 'second', 'third'],
    ]);

    expect($configuration->toArray()['steps'])
        ->toBe(['first', 'second', 'third']);
});

it('produces deterministic JSON regardless of associative key order', function (): void {
    $first = new WorkflowConfiguration([
        'z' => 1,
        'a' => [
            'y' => 2,
            'b' => 3,
        ],
    ]);

    $second = new WorkflowConfiguration([
        'a' => [
            'b' => 3,
            'y' => 2,
        ],
        'z' => 1,
    ]);

    expect($first->toCanonicalJson())
        ->toBe($second->toCanonicalJson());
});

it('preserves the distinction between integers and floating point values', function (): void {
    $integer = new WorkflowConfiguration(['value' => 1]);
    $float = new WorkflowConfiguration(['value' => 1.0]);

    expect($integer->toCanonicalJson())
        ->not->toBe($float->toCanonicalJson());
});

it('rejects invalid UTF-8 strings', function (): void {
    new WorkflowConfiguration([
        'description' => "\xB1\x31",
    ]);
})->throws(InvalidArgumentException::class);

it('rejects invalid UTF-8 strings in nested configuration', function (): void {
    new WorkflowConfiguration([
        'metadata' => [
            'description' => "\xB1\x31",
        ],
    ]);
})->throws(InvalidArgumentException::class);
