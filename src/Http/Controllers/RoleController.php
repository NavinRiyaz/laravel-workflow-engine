<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Http\Controllers;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\JsonResponse;
use NavinPrakash\LaravelWorkflow\Application\Contracts\RoleDirectory;
use NavinPrakash\LaravelWorkflow\Application\DTOs\RoleOption;

/** The roles the designer offers as assignees (ADR-088). */
final readonly class RoleController
{
    public function __construct(
        private Gate $gate,
    ) {}

    public function index(RoleDirectory $directory): JsonResponse
    {
        $this->gate->authorize('workflow.edit');

        $roles = $directory->roles();

        return new JsonResponse([
            'data' => array_map(
                fn (RoleOption $role): array => ['id' => $role->id, 'label' => $role->label],
                $roles ?? [],
            ),
            'meta' => ['configured' => $roles !== null],
        ]);
    }
}
