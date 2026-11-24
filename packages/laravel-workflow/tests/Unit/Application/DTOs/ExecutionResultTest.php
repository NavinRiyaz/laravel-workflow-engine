<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Application\DTOs\ExecutionResult;
use NavinPrakash\LaravelWorkflow\Application\Enums\ExecutionResultStatus;

it('creates a completed result', function (): void {
    $result = ExecutionResult::completed(
        output: ['approved' => true],
        contextData: ['status' => 'approved'],
    );

    expect($result->status())->toBe(ExecutionResultStatus::Completed)
        ->and($result->output())->toBe(['approved' => true])
        ->and($result->contextData())->toBe(['status' => 'approved']);
});

it('creates a waiting result', function (): void {
    $result = ExecutionResult::waiting(
        output: ['reason' => 'awaiting_approval'],
    );

    expect($result->status())->toBe(ExecutionResultStatus::Waiting)
        ->and($result->output())->toBe(['reason' => 'awaiting_approval'])
        ->and($result->contextData())->toBeNull();
});

it('creates a completed result with empty output by default', function (): void {
    $result = ExecutionResult::completed();

    expect($result->status())->toBe(ExecutionResultStatus::Completed)
        ->and($result->output())->toBe([])
        ->and($result->contextData())->toBeNull();
});

it('rejects non JSON-compatible output', function (): void {
    expect(fn () => ExecutionResult::completed(
        output: ['callback' => fn () => true],
    ))->toThrow(InvalidArgumentException::class);
});

it('rejects non JSON-compatible context data', function (): void {
    expect(fn () => ExecutionResult::completed(
        contextData: ['callback' => fn () => true],
    ))->toThrow(InvalidArgumentException::class);
});
