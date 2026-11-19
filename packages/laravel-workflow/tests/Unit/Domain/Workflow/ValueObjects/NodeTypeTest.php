<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;

it('creates a node type from a valid identifier', function (string $value): void {
    $nodeType = new NodeType($value);

    expect($nodeType->value())->toBe($value);
})->with([
    'simple identifier' => 'review',
    'nested identifier' => 'trigger.start',
    'custom identifier' => 'acme.document-verification',
]);

it('rejects an empty identifier', function (): void {
    new NodeType('');
})->throws(InvalidArgumentException::class);

it('rejects identifiers with surrounding whitespace', function (): void {
    new NodeType(' review ');
})->throws(InvalidArgumentException::class);

it('rejects uppercase identifiers', function (): void {
    new NodeType('Review');
})->throws(InvalidArgumentException::class);

it('rejects identifiers containing invalid characters', function (string $value): void {
    new NodeType($value);
})->with([
    'spaces' => 'document review',
    'underscore' => 'document_review',
    'slash' => 'document/review',
    'PHP class name' => 'App\\Workflow\\ReviewNode',
    'leading dot' => '.review',
    'trailing dot' => 'review.',
    'consecutive dots' => 'review..approval',
])->throws(InvalidArgumentException::class);

it('compares node types by value', function (): void {
    $first = new NodeType('review');
    $second = new NodeType('review');
    $third = new NodeType('approval');

    expect($first->equals($second))->toBeTrue()
        ->and($first->equals($third))->toBeFalse();
});

it('converts the node type to its string representation', function (): void {
    $nodeType = new NodeType('review');

    expect((string) $nodeType)->toBe('review');
});
