<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

it('creates a public identifier from a valid UUIDv7', function (): void {

    $id = PublicId::fromString(
        '01934f2e-7b8c-7a21-9d4e-123456789abc'
    );

    expect($id->toString())
        ->toBeString('01934f2e-7b8c-7a21-9d4e-123456789abc');

});

it('normalizes uppercase UUIDv7 values to lowercase', function (): void {
    $id = PublicId::fromString(
        '01934F2E-7B8C-7A21-9D4E-123456789ABC'
    );

    expect($id->toString())
        ->toBe('01934f2e-7b8c-7a21-9d4e-123456789abc');
});

it('rejects UUIDs that are not version 7', function (): void {
    expect(fn () => PublicId::fromString(
        '01934f2e-7b8c-4a21-9d4e-123456789abc'
    ))->toThrow(InvalidArgumentException::class);
});

it('rejects UUIDs with an invalid variant', function (): void {
    expect(fn () => PublicId::fromString(
        '01934f2e-7b8c-7a21-7d4e-123456789abc'
    ))->toThrow(InvalidArgumentException::class);
});

it('rejects malformed UUID strings', function (): void {
    expect(fn () => PublicId::fromString('not-a-uuid'))
        ->toThrow(InvalidArgumentException::class);
});

it('compares identifiers by value', function (): void {
    $first = PublicId::fromString(
        '01934f2e-7b8c-7a21-9d4e-123456789abc'
    );

    $second = PublicId::fromString(
        '01934F2E-7B8C-7A21-9D4E-123456789ABC'
    );

    expect($first->equals($second))->toBeTrue();
});

it('converts to a string', function (): void {
    $id = PublicId::fromString(
        '01934f2e-7b8c-7a21-9d4e-123456789abc'
    );

    expect((string) $id)
        ->toBe('01934f2e-7b8c-7a21-9d4e-123456789abc');
});
