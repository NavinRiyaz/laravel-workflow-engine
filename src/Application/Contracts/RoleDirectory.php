<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\Contracts;

use NavinPrakash\LaravelWorkflow\Application\DTOs\RoleOption;

/**
 * The host's roles, for choosing assignees in the designer (ADR-088).
 */
interface RoleDirectory
{
    /**
     * @return list<RoleOption>|null Sorted by label; null when the host keeps no roles table.
     */
    public function roles(): ?array;
}
