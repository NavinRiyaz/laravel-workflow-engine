<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Http\Controllers;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowVersionNotFound;
use NavinPrakash\LaravelWorkflow\Application\UseCases\PublishWorkflowVersion;
use NavinPrakash\LaravelWorkflow\Application\UseCases\SaveDraftGraph;
use NavinPrakash\LaravelWorkflow\Application\UseCases\ValidateWorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Http\Resources\VersionResource;

final readonly class VersionController
{
    public function __construct(
        private Gate $gate,
        private WorkflowVersionRepository $workflowVersions,
    ) {}

    public function show(string $version): JsonResponse
    {
        $this->gate->authorize('workflow.view');

        return $this->versionResponse($this->versionId($version));
    }

    public function saveGraph(Request $request, string $version, SaveDraftGraph $saveGraph): JsonResponse
    {
        $this->gate->authorize('workflow.edit');

        $input = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'nodes' => ['present', 'array'],
            'transitions' => ['present', 'array'],
        ]);

        // Detailed graph rules are checked by the use case, which explains
        // each problem in an invalid_workflow_graph response.
        $saved = $saveGraph->execute(
            $this->versionId($version),
            (int) $input['revision'],
            ['nodes' => $input['nodes'], 'transitions' => $input['transitions']],
        );

        return new VersionResource($saved)->response();
    }

    public function validate(string $version, ValidateWorkflowVersion $validator): JsonResponse
    {
        $this->gate->authorize('workflow.edit');

        $validator->execute($this->versionId($version));

        return new JsonResponse(['data' => ['valid' => true]]);
    }

    public function publish(string $version, PublishWorkflowVersion $publish): JsonResponse
    {
        $this->gate->authorize('workflow.publish');

        $versionId = $this->versionId($version);
        $publish->execute($versionId);

        return $this->versionResponse($versionId);
    }

    private function versionResponse(PublicId $versionId): JsonResponse
    {
        $version = $this->workflowVersions->findById($versionId)
            ?? throw WorkflowVersionNotFound::withId($versionId->toString());

        return new VersionResource($version)->response();
    }

    private function versionId(string $version): PublicId
    {
        try {
            return PublicId::fromString($version);
        } catch (InvalidArgumentException) {
            // A malformed ID cannot name any version.
            throw WorkflowVersionNotFound::withId($version);
        }
    }
}
