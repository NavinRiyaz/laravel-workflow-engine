<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Application\Contracts\ActionHandler;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionInput;
use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionResult;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ActionHandlerNotFound;
use NavinPrakash\LaravelWorkflow\Application\Services\ActionHandlerRegistry;

function createCompletingActionHandler(): ActionHandler
{
    return new class implements ActionHandler
    {
        public function handle(ExecutionInput $input): ExecutionResult
        {
            return ExecutionResult::completed();
        }
    };
}

it('registers and resolves a handler for an action', function (): void {
    $handler = createCompletingActionHandler();
    $registry = new ActionHandlerRegistry;

    $registry->register('documents.generate', $handler);

    expect($registry->has('documents.generate'))->toBeTrue()
        ->and($registry->get('documents.generate'))->toBe($handler);
});

it('rejects duplicate handler registration', function (): void {
    $registry = new ActionHandlerRegistry;

    $registry->register('documents.generate', createCompletingActionHandler());

    expect(fn () => $registry->register('documents.generate', createCompletingActionHandler()))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects invalid action identifiers', function (string $action): void {
    (new ActionHandlerRegistry)->register($action, createCompletingActionHandler());
})->with([
    'empty' => '',
    'uppercase' => 'Documents.Generate',
    'spaces' => 'documents generate',
    'PHP class name' => 'App\\Actions\\GenerateDocument',
    'trailing dot' => 'documents.',
])->throws(InvalidArgumentException::class);

it('throws when no handler is registered for an action', function (): void {
    expect(fn () => (new ActionHandlerRegistry)->get('documents.unknown'))
        ->toThrow(ActionHandlerNotFound::class);
});

it('reports whether a handler is registered', function (): void {
    $registry = new ActionHandlerRegistry;

    expect($registry->has('documents.generate'))->toBeFalse();

    $registry->register('documents.generate', createCompletingActionHandler());

    expect($registry->has('documents.generate'))->toBeTrue();
});
