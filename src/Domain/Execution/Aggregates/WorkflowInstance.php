<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Execution\Aggregates;

use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowInstanceStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\ValueObjects\ExecutionContext;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

final class WorkflowInstance
{
    private WorkflowInstanceStatus $status;

    private ExecutionContext $executionContext;

    private ?DateTimeImmutable $cancelledAt = null;

    private ?string $cancelledBy = null;

    private ?string $cancellationReason = null;

    public function __construct(
        private readonly PublicId $id,
        private readonly PublicId $workflowVersionId,
        private readonly string $subjectType,
        private readonly string $subjectId,
        ?ExecutionContext $executionContext = null,
        private readonly ?string $startedBy = null,
    ) {
        if (trim($subjectType) === '' || trim($subjectId) === '') {
            throw new DomainException(
                'A workflow instance requires a valid business subject reference.'
            );
        }

        if ($startedBy !== null && trim($startedBy) === '') {
            throw new DomainException('A workflow instance starter cannot be blank.');
        }

        $this->status = WorkflowInstanceStatus::Pending;
        $this->executionContext = $executionContext ?? new ExecutionContext;
    }

    public static function reconstitute(
        PublicId $id,
        PublicId $workflowVersionId,
        string $subjectType,
        string $subjectId,
        WorkflowInstanceStatus $status,
        ?ExecutionContext $executionContext = null,
        ?DateTimeImmutable $cancelledAt = null,
        ?string $cancelledBy = null,
        ?string $cancellationReason = null,
        ?string $startedBy = null,
    ): self {
        $metadataProvided = $cancelledAt !== null
            || $cancelledBy !== null
            || $cancellationReason !== null;

        if (
            $metadataProvided
            && (
                $status !== WorkflowInstanceStatus::Cancelled
                || $cancelledAt === null
                || $cancelledBy === null
                || $cancellationReason === null
            )
        ) {
            throw new DomainException(
                'Cancellation metadata must be complete and belong to a cancelled workflow instance.'
            );
        }

        $instance = new self(
            $id,
            $workflowVersionId,
            $subjectType,
            $subjectId,
            $executionContext,
            $startedBy,
        );

        $instance->status = $status;

        if ($metadataProvided) {
            $instance->cancelledAt = $cancelledAt->setTimezone(new DateTimeZone('UTC'));
            $instance->cancelledBy = self::validateCancelledBy($cancelledBy);
            $instance->cancellationReason = self::validateCancellationReason($cancellationReason);
        }

        return $instance;
    }

    public function id(): PublicId
    {
        return $this->id;
    }

    public function workflowVersionId(): PublicId
    {
        return $this->workflowVersionId;
    }

    public function subjectType(): string
    {
        return $this->subjectType;
    }

    public function subjectId(): string
    {
        return $this->subjectId;
    }

    /**
     * Who started the workflow, when known (ADR-083).
     */
    public function startedBy(): ?string
    {
        return $this->startedBy;
    }

    public function status(): WorkflowInstanceStatus
    {
        return $this->status;
    }

    public function executionContext(): ExecutionContext
    {
        return $this->executionContext;
    }

    public function cancelledAt(): ?DateTimeImmutable
    {
        return $this->cancelledAt;
    }

    public function cancelledBy(): ?string
    {
        return $this->cancelledBy;
    }

    public function cancellationReason(): ?string
    {
        return $this->cancellationReason;
    }

    /**
     * Replace the complete execution context.
     *
     * @param  array<array-key, mixed>  $data
     */
    public function updateExecutionContext(
        int $expectedVersion,
        array $data,
    ): void {
        $this->executionContext = $this->executionContext->replace(
            expectedVersion: $expectedVersion,
            data: $data,
        );
    }

    public function start(): void
    {
        $this->ensureStatus(WorkflowInstanceStatus::Pending);

        $this->status = WorkflowInstanceStatus::Running;
    }

    public function wait(): void
    {
        $this->ensureStatus(WorkflowInstanceStatus::Running);

        $this->status = WorkflowInstanceStatus::Waiting;
    }

    public function resume(): void
    {
        $this->ensureStatus(WorkflowInstanceStatus::Waiting);

        $this->status = WorkflowInstanceStatus::Running;
    }

    /**
     * Pause the workflow while the applicant clarifies (ADR-063). Not terminal.
     */
    public function returnForClarification(): void
    {
        $this->ensureStatus(WorkflowInstanceStatus::Waiting);

        $this->status = WorkflowInstanceStatus::Returned;
    }

    /**
     * Continue a returned workflow after the applicant resubmits (ADR-063).
     */
    public function resubmit(): void
    {
        $this->ensureStatus(WorkflowInstanceStatus::Returned);

        $this->status = WorkflowInstanceStatus::Waiting;
    }

    public function complete(): void
    {
        $this->ensureStatus(WorkflowInstanceStatus::Running);

        $this->status = WorkflowInstanceStatus::Completed;
    }

    public function fail(): void
    {
        $this->ensureStatus(
            WorkflowInstanceStatus::Running,
            WorkflowInstanceStatus::Waiting,
        );

        $this->status = WorkflowInstanceStatus::Failed;
    }

    public function cancel(
        DateTimeImmutable $cancelledAt,
        string $cancelledBy,
        string $reason,
    ): void {
        $this->ensureStatus(
            WorkflowInstanceStatus::Pending,
            WorkflowInstanceStatus::Running,
            WorkflowInstanceStatus::Waiting,
            WorkflowInstanceStatus::Returned,
        );

        $validatedActor = self::validateCancelledBy($cancelledBy);
        $validatedReason = self::validateCancellationReason($reason);
        $utcTimestamp = $cancelledAt->setTimezone(new DateTimeZone('UTC'));

        $this->cancelledBy = $validatedActor;
        $this->cancellationReason = $validatedReason;
        $this->cancelledAt = $utcTimestamp;
        $this->status = WorkflowInstanceStatus::Cancelled;
    }

    public function assertValidCancellationRequest(
        string $cancelledBy,
        string $reason,
    ): void {
        self::validateCancelledBy($cancelledBy);
        self::validateCancellationReason($reason);
    }

    private static function validateCancelledBy(string $cancelledBy): string
    {
        $cancelledBy = trim($cancelledBy);

        if ($cancelledBy === '') {
            throw new DomainException('A cancellation actor is required.');
        }

        $length = preg_match_all('/./us', $cancelledBy);

        if ($length === false || $length > 255) {
            throw new DomainException(
                'A cancellation actor must not exceed 255 characters.'
            );
        }

        return $cancelledBy;
    }

    private static function validateCancellationReason(string $reason): string
    {
        $reason = trim($reason);
        $length = preg_match_all('/./us', $reason);

        if ($reason === '' || $length === false || $length > 1000) {
            throw new DomainException(
                'A cancellation reason is required and must not exceed 1,000 characters.'
            );
        }

        return $reason;
    }

    private function ensureStatus(
        WorkflowInstanceStatus ...$allowedStatuses,
    ): void {
        if (! in_array($this->status, $allowedStatuses, true)) {
            throw new DomainException(sprintf(
                'Cannot perform this operation while workflow instance is %s.',
                $this->status->value,
            ));
        }
    }
}
