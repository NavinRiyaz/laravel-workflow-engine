<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Execution\ValueObjects;

use DomainException;
use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\WorkflowConfiguration;

final readonly class ExecutionContext
{
    private WorkflowConfiguration $configuration;

    /**
     * @param  array<array-key, mixed>  $data
     */
    public function __construct(
        private int $version = 0,
        array $data = [],
    ) {
        if ($version < 0) {
            throw new InvalidArgumentException(
                'Execution context version cannot be negative.'
            );
        }

        $this->configuration = new WorkflowConfiguration($data);
    }

    public function version(): int
    {
        return $this->version;
    }

    /**
     * @return array<string, mixed>
     */
    public function data(): array
    {
        return $this->configuration->toArray();
    }

    public function get(string $key): mixed
    {
        return $this->data()[$key] ?? null;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data());
    }

    /**
     * Replace the complete context using optimistic version checking.
     *
     * @param  array<array-key, mixed>  $data
     */
    public function replace(
        int $expectedVersion,
        array $data,
    ): self {
        if ($expectedVersion !== $this->version) {
            throw new DomainException(sprintf(
                'Execution context version mismatch. Expected %d, current version is %d.',
                $expectedVersion,
                $this->version,
            ));
        }

        if ($this->version === PHP_INT_MAX) {
            throw new DomainException(
                'Execution context version limit has been reached.'
            );
        }

        return new self(
            version: $this->version + 1,
            data: $data,
        );
    }
}
