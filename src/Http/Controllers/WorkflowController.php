<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Http\Controllers;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowCatalog;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowDefinitionRepository;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowDefinitionNotFound;
use NavinPrakash\LaravelWorkflow\Application\UseCases\CreateDraftVersion;
use NavinPrakash\LaravelWorkflow\Application\UseCases\CreateWorkflowDefinition;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Http\Resources\VersionResource;
use NavinPrakash\LaravelWorkflow\Http\Resources\VersionSummaryResource;
use NavinPrakash\LaravelWorkflow\Http\Resources\WorkflowResource;

final readonly class WorkflowController
{
    public function __construct(
        private Gate $gate,
    ) {}

    public function index(Request $request, WorkflowCatalog $catalog): JsonResponse
    {
        $this->gate->authorize('workflow.view');

        $input = $request->validate([
            'limit' => ['sometimes', 'integer', 'between:1,200'],
            'after' => ['sometimes', 'string'],
        ]);

        $limit = (int) ($input['limit'] ?? 50);

        try {
            $workflows = $catalog->workflows(
                $limit,
                isset($input['after']) ? PublicId::fromString($input['after']) : null,
            );
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['after' => 'The cursor does not exist.']);
        }

        $last = end($workflows);

        return WorkflowResource::collection($workflows)
            ->additional(['meta' => [
                'next_cursor' => count($workflows) === $limit && $last !== false ? $last->id()->toString() : null,
            ]])
            ->response();
    }

    public function store(Request $request, CreateWorkflowDefinition $createWorkflow): JsonResponse
    {
        $this->gate->authorize('workflow.edit');

        $input = $request->validate([
            'key' => ['required', 'string', 'max:100', 'regex:/\A[a-z][a-z0-9_]*\z/'],
            'name' => ['required', 'string', 'max:255'],
        ]);

        return new WorkflowResource($createWorkflow->execute($input['key'], $input['name']))
            ->response()
            ->setStatusCode(201);
    }

    public function versions(
        string $key,
        WorkflowDefinitionRepository $workflowDefinitions,
        WorkflowCatalog $catalog,
    ): JsonResponse {
        $this->gate->authorize('workflow.view');

        $definition = $workflowDefinitions->findByKey($key)
            ?? throw WorkflowDefinitionNotFound::withKey($key);

        return VersionSummaryResource::collection($catalog->versionsOf($definition->id()))->response();
    }

    public function createDraft(string $key, CreateDraftVersion $createDraft): JsonResponse
    {
        $this->gate->authorize('workflow.edit');

        return new VersionResource($createDraft->execute($key))
            ->response()
            ->setStatusCode(201);
    }
}
