<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities;

use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\TransitionType;

final readonly class WorkflowTransition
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
        private PublicId $sourceNodeId,
        private PublicId $targetNodeId,
        private TransitionType $type,
        array $configuration,
    ) {
        $validatedConfiguration = [];

        foreach ($configuration as $key => $value) {
            if (! is_string($key)) {
                throw new InvalidArgumentException(
                    'Transition configuration must use string keys.'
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

    public function sourceNodeId(): PublicId
    {
        return $this->sourceNodeId;
    }

    public function targetNodeId(): PublicId
    {
        return $this->targetNodeId;
    }

    public function type(): TransitionType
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
}
