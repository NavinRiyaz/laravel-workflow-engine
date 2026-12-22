<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates;

use DomainException;
use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\WorkflowDefinitionStatus;

final class WorkflowDefinition
{
    private WorkflowDefinitionStatus $status;

    public function __construct(
        private readonly PublicId $id,
        private readonly string $key,
        private readonly string $name,
    ) {
        // The key is used in code and URLs and never changes (ADR-077).
        if (preg_match('/\A[a-z][a-z0-9_]{0,99}\z/', $key) !== 1) {
            throw new InvalidArgumentException(
                'A workflow key must start with a lowercase letter and contain only lowercase letters, digits and underscores, at most 100 characters.'
            );
        }

        if (trim($name) === '' || mb_strlen($name) > 255) {
            throw new InvalidArgumentException(
                'A workflow name must not be blank or longer than 255 characters.'
            );
        }

        $this->status = WorkflowDefinitionStatus::Active;
    }

    public static function reconstitute(
        PublicId $id,
        string $key,
        string $name,
        WorkflowDefinitionStatus $status,
    ): self {
        $definition = new self($id, $key, $name);
        $definition->status = $status;

        return $definition;
    }

    public function id(): PublicId
    {
        return $this->id;
    }

    public function key(): string
    {
        return $this->key;
    }

    public function name(): string
    {
        return $this->name;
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
