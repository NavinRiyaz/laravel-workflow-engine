<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Execution\ValueObjects\ExecutionContext;

it('creates an empty context at version zero', function (): void {
    $context = new ExecutionContext;

    expect($context->version())->toBe(0)
        ->and($context->data())->toBe([]);
});

it('stores execution context data', function (): void {
    $context = new ExecutionContext(
        data: [
            'application_id' => 1001,
            'review_status' => 'pending',
            'metadata' => [
                'region' => 'Chennai',
            ],
        ],
    );

    expect($context->get('application_id'))->toBe(1001)
        ->and($context->get('review_status'))->toBe('pending')
        ->and($context->has('metadata'))->toBeTrue();
});

it('returns null for a missing context key', function (): void {
    $context = new ExecutionContext;

    expect($context->get('missing'))->toBeNull()
        ->and($context->has('missing'))->toBeFalse();
});

it('replaces context data and increments its version', function (): void {
    $context = new ExecutionContext(
        data: ['status' => 'pending'],
    );

    $updated = $context->replace(
        expectedVersion: 0,
        data: ['status' => 'approved'],
    );

    expect($context->version())->toBe(0)
        ->and($context->get('status'))->toBe('pending')
        ->and($updated->version())->toBe(1)
        ->and($updated->get('status'))->toBe('approved');
});

it('rejects a stale expected version', function (): void {
    $context = new ExecutionContext(
        version: 2,
        data: ['status' => 'pending'],
    );

    expect(fn () => $context->replace(
        expectedVersion: 1,
        data: ['status' => 'approved'],
    ))->toThrow(DomainException::class);
});

it('rejects a negative version', function (): void {
    expect(fn () => new ExecutionContext(version: -1))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects invalid context data', function (): void {
    expect(fn () => new ExecutionContext(
        data: ['callback' => fn () => true],
    ))->toThrow(InvalidArgumentException::class);
});
