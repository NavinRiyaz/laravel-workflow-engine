<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities;

use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;

final readonly class WorkflowNode
{
    /**
     * @var array<string, mixed>
     */
    private array $configuration;

    /**
     * @param  array<array-key, mixed>  $configuration
     */
    public function __construct(
        private PublicId $id,
        private NodeType $type,
        array $configuration,
    ) {
        $validatedConfiguration = [];

        foreach ($configuration as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidArgumentException(
                    'Node configuration must use string keys.'
                );
            }

            $validatedConfiguration[$key] = $value;
        }

        $this->configuration = $validatedConfiguration;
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
        return $this->configuration;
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
