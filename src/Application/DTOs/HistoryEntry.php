<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\DTOs;

use DateTimeImmutable;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowEventType;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

/**
 * One recorded event of a workflow instance (ADR-072).
 */
final readonly class HistoryEntry
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        private PublicId $id,
        private WorkflowEventType $type,
        private ?PublicId $nodeExecutionId,
        private ?string $actor,
        private array $data,
        private DateTimeImmutable $occurredAt,
    ) {}

    public function id(): PublicId
    {
        return $this->id;
    }

    public function type(): WorkflowEventType
    {
        return $this->type;
    }

    public function nodeExecutionId(): ?PublicId
    {
        return $this->nodeExecutionId;
    }

    public function actor(): ?string
    {
        return $this->actor;
    }

    /**
     * @return array<string, mixed>
     */
    public function data(): array
    {
        return $this->data;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
