<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities;

use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\WorkflowConfiguration;

final readonly class WorkflowNode
{
    private WorkflowConfiguration $configuration;

    /**
     * @param  array<array-key, mixed>  $configuration
     */
    public function __construct(
        private PublicId $id,
        private NodeType $type,
        array $configuration,
    ) {
        $this->configuration = new WorkflowConfiguration($configuration);
    }

    public function id(): PublicId
    {
        return $this->id;
    }

    public function type(): NodeType
    {
        return $this->type;
    }

    /**
     * @return array<string, mixed>
     */
    public function configuration(): array
    {
        return $this->configuration->toArray();
    }

    /**
     * The registered action identifier an action node invokes, if configured.
     */
    public function action(): ?string
    {
        $action = $this->configuration()['action'] ?? null;

        return is_string($action) && $action !== '' ? $action : null;
    }

    /**
     * @param  array<array-key, mixed>  $configuration
     */
    public function withConfiguration(array $configuration): self
    {
        return new self(
            $this->id,
            $this->type,
            $configuration,
        );
    }
}
