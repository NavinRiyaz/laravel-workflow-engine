<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Workflow\Entities;

use DomainException;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\Enums\ResubmissionAssignment;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\ApprovalRule;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\AssignmentTarget;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\JoinRule;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\NodeType;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\SeparationOfDuties;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\TaskDeadline;
use NavinPrakash\LaravelWorkflow\Domain\Workflow\ValueObjects\WorkflowConfiguration;

final readonly class WorkflowNode
{
    private WorkflowConfiguration $configuration;

    /**
     * @param  array<array-key, mixed>  $configuration
     */
    public function __construct(
        private PublicId $id,
        private NodeType $type,
        array $configuration,
    ) {
        $this->configuration = new WorkflowConfiguration($configuration);
    }

    public function id(): PublicId
    {
        return $this->id;
    }

    public function type(): NodeType
    {
        return $this->type;
    }

    /**
     * @return array<string, mixed>
     */
    public function configuration(): array
    {
        return $this->configuration->toArray();
    }

    /**
     * The registered action identifier an action node invokes, if configured.
     */
    public function action(): ?string
    {
        $action = $this->configuration()['action'] ?? null;

        return is_string($action) && $action !== '' ? $action : null;
    }

    /**
     * The optional name of a human task shown to people (ADR-080).
     * Publication rejects a title that is not a non-blank string.
     */
    public function title(): ?string
    {
        $title = $this->configuration()['title'] ?? null;

        return is_string($title) && trim($title) !== '' ? $title : null;
    }

    /**
     * The outcomes a human task can be completed with (ADR-068).
     *
     * @return list<string>
     */
    public function outcomes(): array
    {
        $outcomes = $this->configuration()['outcomes'] ?? [];

        if (! is_array($outcomes) || ! array_is_list($outcomes)) {
            return [];
        }

        $validOutcomes = [];

        foreach ($outcomes as $outcome) {
            // A malformed list is treated as no outcomes, so publication rejects it.
            if (! is_string($outcome)) {
                return [];
            }

            $validOutcomes[] = $outcome;
        }

        return $validOutcomes;
    }

    /**
     * The targets a human task is assigned to (ADR-074).
     *
     * @return list<AssignmentTarget>
     *
     * @throws DomainException When the configuration is malformed.
     */
    public function assignees(): array
    {
        $assignees = $this->configuration()['assignees'] ?? [];

        if (! is_array($assignees) || ! array_is_list($assignees)) {
            throw new DomainException('Human task assignees must be a list.');
        }

        return array_map(AssignmentTarget::fromConfiguration(...), $assignees);
    }

    /**
     * Any assignee decides unless the task configures an approval rule.
     *
     * @throws DomainException When the rule is malformed.
     */
    public function approval(): ApprovalRule
    {
        $configuration = $this->configuration();

        return array_key_exists('approval', $configuration)
            ? ApprovalRule::fromConfiguration($configuration['approval'])
            : ApprovalRule::any();
    }

    /**
     * When this human task is due (ADR-086), or null without a deadline.
     *
     * @throws DomainException When the deadline is malformed.
     */
    public function deadline(): ?TaskDeadline
    {
        return TaskDeadline::fromConfiguration($this->configuration());
    }

    /**
     * How many branches this join waits for (ADR-084); all by default.
     *
     * @throws DomainException When the rule is malformed.
     */
    public function joinRule(): JoinRule
    {
        return JoinRule::fromConfiguration($this->configuration());
    }

    /**
     * Who must not decide this human task (ADR-083); nobody by default.
     *
     * @throws DomainException When the rules are malformed.
     */
    public function separationOfDuties(): SeparationOfDuties
    {
        $configuration = $this->configuration();

        return array_key_exists('separation_of_duties', $configuration)
            ? SeparationOfDuties::fromConfiguration($configuration['separation_of_duties'])
            : SeparationOfDuties::none();
    }

    /**
     * A multi-approval task is resubmitted to everyone on the node, so all
     * assignees vote again (ADR-081).
     *
     * @throws DomainException When the policy is unknown.
     */
    public function resubmissionAssignment(): ResubmissionAssignment
    {
        $default = $this->approval()->isMultiApproval()
            ? ResubmissionAssignment::NodeAssignment
            : ResubmissionAssignment::PreviousAssignee;

        $policy = $this->configuration()['resubmission_assignment'] ?? $default->value;

        return (is_string($policy) ? ResubmissionAssignment::tryFrom($policy) : null)
            ?? throw new DomainException('A human task has an unknown resubmission assignment policy.');
    }

    /**
     * @throws DomainException When the target is missing or malformed.
     */
    public function specificAssignee(): AssignmentTarget
    {
        return AssignmentTarget::fromConfiguration(
            $this->configuration()['specific_assignee'] ?? null,
        );
    }

    /**
     * @param  array<array-key, mixed>  $configuration
     */
    public function withConfiguration(array $configuration): self
    {
        return new self(
            $this->id,
            $this->type,
            $configuration,
        );
    }
}
