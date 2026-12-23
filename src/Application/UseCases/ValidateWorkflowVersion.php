<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Application\UseCases;

use DomainException;
use NavinPrakash\LaravelWorkflow\Application\Contracts\RoleDirectory;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowVersionRepository;
use NavinPrakash\LaravelWorkflow\Application\DTOs\RoleOption;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ActionHandlerNotFound;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\InvalidWorkflowGraph;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\WorkflowVersionNotFound;
use NavinPrakash\LaravelWorkflow\Application\Services\ActionHandlerRegistry;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Aggregates\WorkflowVersion;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\ResubmissionAssignment;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Services\GraphValidator;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\GraphValidationResult;

/**
 * Check a version against every publication rule without publishing it.
 */
final readonly class ValidateWorkflowVersion
{
    public function __construct(
        private WorkflowVersionRepository $workflowVersions,
        private GraphValidator $graphValidator,
        private ActionHandlerRegistry $actionHandlers,
        private ?RoleDirectory $roles = null,
    ) {}

    /**
     * @throws InvalidWorkflowGraph
     * @throws ActionHandlerNotFound
     */
    public function execute(PublicId $versionId): void
    {
        $version = $this->workflowVersions->findById($versionId)
            ?? throw WorkflowVersionNotFound::withId($versionId->toString());

        $this->validate($version);
    }

    /**
     * @throws InvalidWorkflowGraph
     * @throws ActionHandlerNotFound
     */
    public function validate(WorkflowVersion $version): GraphValidationResult
    {
        try {
            $result = $this->graphValidator->validate($version);
        } catch (DomainException $exception) {
            throw InvalidWorkflowGraph::because($exception->getMessage(), $exception);
        }

        foreach ($version->nodes() as $node) {
            $action = $node->action();

            if ($node->type()->isAction() && $action !== null && ! $this->actionHandlers->has($action)) {
                throw ActionHandlerNotFound::forAction($action);
            }
        }

        $this->ensureRolesExist($version);

        return $result;
    }

    /**
     * A role picked in the designer must still be in the host's roles table
     * (ADR-088). Without a roles table the host's own resolver decides.
     *
     * @throws InvalidWorkflowGraph
     */
    private function ensureRolesExist(WorkflowVersion $version): void
    {
        $known = $this->roles?->roles();

        if ($known === null) {
            return;
        }

        $knownIds = array_map(fn (RoleOption $role): string => $role->id, $known);

        foreach ($version->nodes() as $node) {
            if (! $node->type()->isHumanTask()) {
                continue;
            }

            $targets = $node->assignees();

            if ($node->resubmissionAssignment() === ResubmissionAssignment::SpecificAssignee) {
                $targets[] = $node->specificAssignee();
            }

            foreach ($targets as $target) {
                if ($target->type() === 'role' && ! in_array($target->id(), $knownIds, true)) {
                    throw InvalidWorkflowGraph::because(sprintf(
                        'A human task is assigned to role "%s", which is not in the roles table.',
                        $target->id(),
                    ));
                }
            }
        }
    }
}
