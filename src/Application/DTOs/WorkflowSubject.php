<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\DTOs;

/**
 * The business record a workflow instance is about, as runtime Gates
 * receive it (ADR-078).
 */
final readonly class WorkflowSubject
{
    public function __construct(
        public string $type,
        public string $id,
    ) {}
}
