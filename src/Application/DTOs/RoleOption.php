<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\DTOs;

/** One role the designer can assign a human task to (ADR-088). */
final readonly class RoleOption
{
    public function __construct(
        public string $id,
        public string $label,
    ) {}
}
