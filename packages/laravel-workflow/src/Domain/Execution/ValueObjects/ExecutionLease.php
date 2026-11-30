<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Execution\ValueObjects;

use DateInterval;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

final readonly class ExecutionLease
{
    private function __construct(
        private PublicId $claimId,
        private DateTimeImmutable $claimedAt,
        private DateTimeImmutable $heartbeatAt,
        private DateTimeImmutable $expiresAt,
        private int $attemptCount,
    ) {
        if ($attemptCount < 1) {
            throw new InvalidArgumentException(
                'An execution lease must have at least one attempt.'
            );
        }

        if ($heartbeatAt < $claimedAt) {
            throw new InvalidArgumentException(
                'The heartbeat timestamp cannot precede the claim timestamp.'
            );
        }

        if ($expiresAt <= $heartbeatAt) {
            throw new InvalidArgumentException(
                'The lease expiration must follow the heartbeat timestamp.'
            );
        }
    }

    public static function claim(
        PublicId $claimId,
        DateTimeImmutable $claimedAt,
        int $leaseDurationSeconds,
        int $attemptCount,
    ): self {
        if ($leaseDurationSeconds < 1) {
            throw new InvalidArgumentException(
                'The lease duration must be at least one second.'
            );
        }

        return new self(
            claimId: $claimId,
            claimedAt: $claimedAt,
            heartbeatAt: $claimedAt,
            expiresAt: $claimedAt->add(
                new DateInterval('PT'.$leaseDurationSeconds.'S')
            ),
            attemptCount: $attemptCount,
        );
    }

    public static function reconstitute(
        PublicId $claimId,
        DateTimeImmutable $claimedAt,
        DateTimeImmutable $heartbeatAt,
        DateTimeImmutable $expiresAt,
        int $attemptCount,
    ): self {
        return new self(
            claimId: $claimId,
            claimedAt: $claimedAt,
            heartbeatAt: $heartbeatAt,
            expiresAt: $expiresAt,
            attemptCount: $attemptCount,
        );
    }

    public function claimId(): PublicId
    {
        return $this->claimId;
    }

    public function claimedAt(): DateTimeImmutable
    {
        return $this->claimedAt;
    }

    public function heartbeatAt(): DateTimeImmutable
    {
        return $this->heartbeatAt;
    }

    public function expiresAt(): DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function attemptCount(): int
    {
        return $this->attemptCount;
    }

    public function isExpired(DateTimeImmutable $now): bool
    {
        return $now >= $this->expiresAt;
    }

    public function renew(
        DateTimeImmutable $now,
        int $leaseDurationSeconds,
    ): self {
        if ($this->isExpired($now)) {
            throw new DomainException(
                'An expired execution lease cannot be renewed.'
            );
        }

        if ($now < $this->heartbeatAt) {
            throw new DomainException(
                'The heartbeat timestamp cannot move backwards.'
            );
        }

        if ($leaseDurationSeconds < 1) {
            throw new InvalidArgumentException(
                'The lease duration must be at least one second.'
            );
        }

        return new self(
            claimId: $this->claimId,
            claimedAt: $this->claimedAt,
            heartbeatAt: $now,
            expiresAt: $now->add(
                new DateInterval('PT'.$leaseDurationSeconds.'S')
            ),
            attemptCount: $this->attemptCount,
        );
    }
}
