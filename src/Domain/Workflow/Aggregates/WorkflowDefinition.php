<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates;

use DomainException;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowDefinitionStatus;

final class WorkflowDefinition
{
    private WorkflowDefinitionStatus $status;

    public function __construct(
        private readonly PublicId $id,
    ) {
        $this->status = WorkflowDefinitionStatus::Active;
    }

    public static function reconstitute(
        PublicId $id,
        WorkflowDefinitionStatus $status,
    ): self {
        $definition = new self($id);
        $definition->status = $status;

        return $definition;
    }

    public function id(): PublicId
    {
        return $this->id;
    }

    public function status(): WorkflowDefinitionStatus
    {
        return $this->status;
    }

    public function retire(): void
    {
        if ($this->status === WorkflowDefinitionStatus::Retired) {
            throw new DomainException(
                'A retired workflow definition cannot be retired again.'
            );
        }

        $this->status = WorkflowDefinitionStatus::Retired;
    }
}
