<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\DTOs;

use NavinPrakash\LaravelWorkflow\Application\Enums\ExecutionResultStatus;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\WorkflowConfiguration;

final readonly class ExecutionResult
{
    /**
     * @var array<string, mixed>
     */
    private array $output;

    /**
     * @var array<string, mixed>|null
     */
    private ?array $contextData;

    /**
     * @param  array<array-key, mixed>  $output
     * @param  array<array-key, mixed>|null  $contextData
     */
    private function __construct(
        private ExecutionResultStatus $status,
        array $output,
        ?array $contextData,
    ) {
        $this->output = (new WorkflowConfiguration($output))->toArray();

        $this->contextData = $contextData === null
            ? null
            : (new WorkflowConfiguration($contextData))->toArray();
    }

    /**
     * @param  array<array-key, mixed>  $output
     * @param  array<array-key, mixed>|null  $contextData
     */
    public static function completed(
        array $output = [],
        ?array $contextData = null,
    ): self {
        return new self(
            ExecutionResultStatus::Completed,
            $output,
            $contextData,
        );
    }

    /**
     * @param  array<array-key, mixed>  $output
     * @param  array<array-key, mixed>|null  $contextData
     */
    public static function waiting(
        array $output = [],
        ?array $contextData = null,
    ): self {
        return new self(
            ExecutionResultStatus::Waiting,
            $output,
            $contextData,
        );
    }

    public function status(): ExecutionResultStatus
    {
        return $this->status;
    }

    /**
     * @return array<string, mixed>
     */
    public function output(): array
    {
        return $this->output;
    }

    /**
     * Null means the handler did not request a context replacement.
     *
     * @return array<string, mixed>|null
     */
    public function contextData(): ?array
    {
        return $this->contextData;
    }
}
