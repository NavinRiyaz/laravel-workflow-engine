<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\GraphValidationResult;

it('stores the workflow version identity and graph fingerprint', function () {
    $versionId = PublicId::fromString(
        '019a0000-0000-7000-8000-000000000001'
    );

    $fingerprint = str_repeat('a', 64);

    $result = new GraphValidationResult($versionId, $fingerprint);

    expect($result->workflowVersionId()->equals($versionId))->toBeTrue()
        ->and($result->graphFingerprint())->toBe($fingerprint);
});

it('accepts a valid SHA-256 hexadecimal fingerprint', function () {
    expect(
        fn () => new GraphValidationResult(
            PublicId::fromString('019a0000-0000-7000-8000-000000000001'),
            str_repeat('0123456789abcdef', 4),
        )
    )->not->toThrow(InvalidArgumentException::class);
});

it('rejects a fingerprint shorter than 64 characters', function () {
    expect(
        fn () => new GraphValidationResult(
            PublicId::fromString('019a0000-0000-7000-8000-000000000001'),
            str_repeat('a', 63),
        )
    )->toThrow(InvalidArgumentException::class);
});

it('rejects a fingerprint longer than 64 characters', function () {
    expect(
        fn () => new GraphValidationResult(
            PublicId::fromString('019a0000-0000-7000-8000-000000000001'),
            str_repeat('a', 65),
        )
    )->toThrow(InvalidArgumentException::class);
});

it('rejects non-hexadecimal fingerprint characters', function () {
    expect(
        fn () => new GraphValidationResult(
            PublicId::fromString('019a0000-0000-7000-8000-000000000001'),
            str_repeat('g', 64),
        )
    )->toThrow(InvalidArgumentException::class);
});

it('matches the same workflow version and fingerprint', function () {
    $versionId = PublicId::fromString(
        '019a0000-0000-7000-8000-000000000001'
    );

    $fingerprint = str_repeat('a', 64);

    $result = new GraphValidationResult($versionId, $fingerprint);

    expect($result->matches($versionId, $fingerprint))->toBeTrue();
});

it('does not match a different workflow version', function () {
    $result = new GraphValidationResult(
        PublicId::fromString('019a0000-0000-7000-8000-000000000001'),
        str_repeat('a', 64),
    );

    $differentVersionId = PublicId::fromString(
        '019a0000-0000-7000-8000-000000000002'
    );

    expect($result->matches($differentVersionId, str_repeat('a', 64)))
        ->toBeFalse();
});

it('does not match a different graph fingerprint', function () {
    $versionId = PublicId::fromString(
        '019a0000-0000-7000-8000-000000000001'
    );

    $result = new GraphValidationResult($versionId, str_repeat('a', 64));

    expect($result->matches($versionId, str_repeat('b', 64)))
        ->toBeFalse();
});
