<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\DTOs;

use DateTimeImmutable;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowVersionStatus;

/**
 * A workflow version as a designer lists it, without its graph (ADR-077).
 */
final readonly class VersionSummary
{
    public function __construct(
        private PublicId $id,
        private int $number,
        private WorkflowVersionStatus $status,
        private int $revision,
        private DateTimeImmutable $createdAt,
        private DateTimeImmutable $updatedAt,
    ) {}

    public function id(): PublicId
    {
        return $this->id;
    }

    public function number(): int
    {
        return $this->number;
    }

    public function status(): WorkflowVersionStatus
    {
        return $this->status;
    }

    public function revision(): int
    {
        return $this->revision;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
