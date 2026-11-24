<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Application\Contracts\NodeHandler;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionInput;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionResult;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\NodeHandlerNotFound;
use NavinPrakash\LaravelWorkflow\Application\Services\NodeHandlerRegistry;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;

it('registers and resolves a handler for a node type', function (): void {
    $handler = new class implements NodeHandler
    {
        public function handle(ExecutionInput $input): ExecutionResult
        {
            return ExecutionResult::completed();
        }
    };

    $type = new NodeType('custom.task');
    $registry = new NodeHandlerRegistry;

    $registry->register($type, $handler);

    expect($registry->has($type))->toBeTrue()
        ->and($registry->get($type))->toBe($handler);
});

it('rejects duplicate handler registration', function (): void {
    $handler = new class implements NodeHandler
    {
        public function handle(ExecutionInput $input): ExecutionResult
        {
            return ExecutionResult::completed();
        }
    };

    $type = new NodeType('custom.task');
    $registry = new NodeHandlerRegistry;

    $registry->register($type, $handler);

    expect(fn () => $registry->register($type, $handler))
        ->toThrow(InvalidArgumentException::class);
});

it('throws when no handler is registered for a node type', function (): void {
    $registry = new NodeHandlerRegistry;

    expect(fn () => $registry->get(new NodeType('custom.unknown')))
        ->toThrow(NodeHandlerNotFound::class);
});

it('reports whether a handler is registered', function (): void {
    $registry = new NodeHandlerRegistry;
    $type = new NodeType('custom.task');

    expect($registry->has($type))->toBeFalse();

    $handler = new class implements NodeHandler
    {
        public function handle(ExecutionInput $input): ExecutionResult
        {
            return ExecutionResult::completed();
        }
    };

    $registry->register($type, $handler);

    expect($registry->has($type))->toBeTrue();
});
