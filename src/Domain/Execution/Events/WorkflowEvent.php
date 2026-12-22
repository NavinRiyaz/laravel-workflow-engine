<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Execution\Events;

use DateTimeImmutable;
use DateTimeZone;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowEventType;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\WorkflowConfiguration;

/**
 * Something that happened to a workflow instance. Saved together with the
 * state change that caused it, to history and to the outbox.
 */
final readonly class WorkflowEvent
{
    private DateTimeImmutable $occurredAt;

    /**
     * @var array<string, mixed>
     */
    private array $data;

    /**
     * @param  array<array-key, mixed>  $data
     */
    public function __construct(
        private PublicId $id,
        private PublicId $workflowInstanceId,
        private WorkflowEventType $type,
        DateTimeImmutable $occurredAt,
        array $data = [],
        private ?string $actor = null,
        private ?PublicId $nodeExecutionId = null,
    ) {
        $this->occurredAt = $occurredAt->setTimezone(new DateTimeZone('UTC'));
        $this->data = (new WorkflowConfiguration($data))->toArray();
    }

    public function id(): PublicId
    {
        return $this->id;
    }

    public function workflowInstanceId(): PublicId
    {
        return $this->workflowInstanceId;
    }

    public function type(): WorkflowEventType
    {
        return $this->type;
    }

    public function occurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    /**
     * @return array<string, mixed>
     */
    public function data(): array
    {
        return $this->data;
    }

    public function actor(): ?string
    {
        return $this->actor;
    }

    public function nodeExecutionId(): ?PublicId
    {
        return $this->nodeExecutionId;
    }
}
