<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Execution\ValueObjects\ExecutionLease;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use Symfony\Component\Uid\Uuid;

function createExecutionLease(
    int $duration = 60,
    int $attempt = 1,
): ExecutionLease {
    return ExecutionLease::claim(
        claimId: PublicId::fromString((string) Uuid::v7()),
        claimedAt: new DateTimeImmutable('2026-11-26 10:00:00 UTC'),
        leaseDurationSeconds: $duration,
        attemptCount: $attempt,
    );
}

it('creates a lease with the expected values', function (): void {
    $lease = createExecutionLease();

    expect($lease->attemptCount())->toBe(1)
        ->and($lease->heartbeatAt())->toBe($lease->claimedAt())
        ->and($lease->expiresAt()->getTimestamp())
        ->toBe($lease->claimedAt()->getTimestamp() + 60);
});

it('detects an expired lease', function (): void {
    $lease = createExecutionLease();

    expect($lease->isExpired(
        new DateTimeImmutable('2026-11-26 10:00:59 UTC')
    ))->toBeFalse()
        ->and($lease->isExpired(
            new DateTimeImmutable('2026-11-26 10:01:00 UTC')
        ))->toBeTrue();
});

it('renews a lease without changing its claim identity', function (): void {
    $lease = createExecutionLease();

    $renewed = $lease->renew(
        now: new DateTimeImmutable('2026-11-26 10:00:30 UTC'),
        leaseDurationSeconds: 90,
    );

    expect($renewed->claimId()->equals($lease->claimId()))->toBeTrue()
        ->and($renewed->attemptCount())->toBe(1)
        ->and($renewed->expiresAt()->getTimestamp())
        ->toBe(
            (new DateTimeImmutable('2026-11-26 10:00:30 UTC'))
                ->getTimestamp() + 90
        );
});

it('rejects renewal after expiration', function (): void {
    $lease = createExecutionLease();

    expect(fn () => $lease->renew(
        now: new DateTimeImmutable('2026-11-26 10:01:00 UTC'),
        leaseDurationSeconds: 60,
    ))->toThrow(DomainException::class);
});

it('rejects a heartbeat timestamp that moves backwards', function (): void {
    $lease = createExecutionLease();

    $renewed = $lease->renew(
        now: new DateTimeImmutable('2026-11-26 10:00:30 UTC'),
        leaseDurationSeconds: 60,
    );

    expect(fn () => $renewed->renew(
        now: new DateTimeImmutable('2026-11-26 10:00:20 UTC'),
        leaseDurationSeconds: 60,
    ))->toThrow(DomainException::class);
});

it('rejects invalid lease configuration', function (): void {
    expect(fn () => createExecutionLease(duration: 0))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => createExecutionLease(attempt: 0))
        ->toThrow(InvalidArgumentException::class);
});
