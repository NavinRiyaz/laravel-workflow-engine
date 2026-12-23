<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Execution\Aggregates\WorkflowInstance;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowInstanceStatus;
use NavinPrakash\LaravelWorkflow\Domain\Execution\ValueObjects\ExecutionContext;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use Symfony\Component\Uid\Uuid;

function createWorkflowInstance(): WorkflowInstance
{
    return new WorkflowInstance(
        PublicId::fromString((string) Uuid::v7()),
        PublicId::fromString((string) Uuid::v7()),
        'application',
        'APP-1001',
    );
}

it('creates a pending workflow instance', function (): void {
    $instance = createWorkflowInstance();

    expect($instance->status())
        ->toBe(WorkflowInstanceStatus::Pending)
        ->and($instance->subjectType())
        ->toBe('application')
        ->and($instance->subjectId())
        ->toBe('APP-1001');
});

it('supports the running waiting and resume lifecycle', function (): void {
    $instance = createWorkflowInstance();

    $instance->start();
    expect($instance->status())->toBe(WorkflowInstanceStatus::Running);

    $instance->wait();
    expect($instance->status())->toBe(WorkflowInstanceStatus::Waiting);

    $instance->resume();
    expect($instance->status())->toBe(WorkflowInstanceStatus::Running);

    $instance->complete();
    expect($instance->status())->toBe(WorkflowInstanceStatus::Completed);
});

it('allows a running instance to fail', function (): void {
    $instance = createWorkflowInstance();

    $instance->start();
    $instance->fail();

    expect($instance->status())->toBe(WorkflowInstanceStatus::Failed);
});

it('allows a waiting instance to fail', function (): void {
    $instance = createWorkflowInstance();

    $instance->start();
    $instance->wait();
    $instance->fail();

    expect($instance->status())->toBe(WorkflowInstanceStatus::Failed);
});

it('cancels a pending instance with immutable metadata', function (): void {
    $instance = createWorkflowInstance();
    $timestamp = new DateTimeImmutable('2026-11-30 15:30:00+05:30');

    $instance->cancel(
        cancelledAt: $timestamp,
        cancelledBy: ' user:123 ',
        reason: ' Application withdrawn by the institution. ',
    );

    expect($instance->status())->toBe(WorkflowInstanceStatus::Cancelled)
        ->and($instance->cancelledAt()?->getTimezone()->getName())->toBe('UTC')
        ->and($instance->cancelledAt()?->format('Y-m-d H:i:s'))->toBe('2026-11-30 10:00:00')
        ->and($instance->cancelledBy())->toBe('user:123')
        ->and($instance->cancellationReason())
        ->toBe('Application withdrawn by the institution.');
});

it('allows running and waiting instances to be cancelled', function (): void {
    $running = createWorkflowInstance();
    $running->start();

    $running->cancel(
        new DateTimeImmutable('2026-11-30 10:00:00 UTC'),
        'system:timeout',
        'Execution timed out.',
    );

    $waiting = createWorkflowInstance();
    $waiting->start();
    $waiting->wait();

    $waiting->cancel(
        new DateTimeImmutable('2026-11-30 10:00:00 UTC'),
        'user:123',
        'Request withdrawn.',
    );

    expect($running->status())->toBe(WorkflowInstanceStatus::Cancelled)
        ->and($waiting->status())->toBe(WorkflowInstanceStatus::Cancelled);
});

it('rejects blank cancellation actors and reasons without mutating the instance', function (): void {
    $instance = createWorkflowInstance();
    $timestamp = new DateTimeImmutable('2026-11-30 10:00:00 UTC');

    expect(fn () => $instance->cancel($timestamp, '   ', 'A valid reason.'))
        ->toThrow(DomainException::class);

    expect(fn () => $instance->cancel($timestamp, 'user:123', '   '))
        ->toThrow(DomainException::class);

    expect($instance->status())->toBe(WorkflowInstanceStatus::Pending)
        ->and($instance->cancelledAt())->toBeNull()
        ->and($instance->cancelledBy())->toBeNull()
        ->and($instance->cancellationReason())->toBeNull();
});

it('rejects cancellation reasons longer than 1000 characters', function (): void {
    $instance = createWorkflowInstance();

    expect(fn () => $instance->cancel(
        new DateTimeImmutable('2026-11-30 10:00:00 UTC'),
        'user:123',
        str_repeat('x', 1001),
    ))->toThrow(DomainException::class);

    expect($instance->status())->toBe(WorkflowInstanceStatus::Pending);
});

it('rejects cancellation of completed and failed instances', function (): void {
    $completed = createWorkflowInstance();
    $completed->start();
    $completed->complete();

    $failed = createWorkflowInstance();
    $failed->start();
    $failed->fail();

    $timestamp = new DateTimeImmutable('2026-11-30 10:00:00 UTC');

    expect(fn () => $completed->cancel($timestamp, 'user:123', 'Reason.'))
        ->toThrow(DomainException::class);

    expect(fn () => $failed->cancel($timestamp, 'user:123', 'Reason.'))
        ->toThrow(DomainException::class);
});

it('reconstitutes cancellation metadata and supports legacy cancelled instances', function (): void {
    $id = PublicId::fromString((string) Uuid::v7());
    $versionId = PublicId::fromString((string) Uuid::v7());
    $timestamp = new DateTimeImmutable('2026-11-30 10:00:00+05:30');

    $instance = WorkflowInstance::reconstitute(
        id: $id,
        workflowVersionId: $versionId,
        subjectType: 'application',
        subjectId: 'APP-1001',
        status: WorkflowInstanceStatus::Cancelled,
        cancelledAt: $timestamp,
        cancelledBy: 'user:123',
        cancellationReason: 'Application withdrawn.',
    );

    $legacyInstance = WorkflowInstance::reconstitute(
        id: PublicId::fromString((string) Uuid::v7()),
        workflowVersionId: $versionId,
        subjectType: 'application',
        subjectId: 'APP-1002',
        status: WorkflowInstanceStatus::Cancelled,
    );

    expect($instance->cancelledAt()?->getTimezone()->getName())->toBe('UTC')
        ->and($instance->cancelledBy())->toBe('user:123')
        ->and($instance->cancellationReason())->toBe('Application withdrawn.')
        ->and($legacyInstance->status())->toBe(WorkflowInstanceStatus::Cancelled)
        ->and($legacyInstance->cancelledAt())->toBeNull();
});

it('rejects incomplete cancellation metadata during reconstitution', function (): void {
    expect(fn () => WorkflowInstance::reconstitute(
        id: PublicId::fromString((string) Uuid::v7()),
        workflowVersionId: PublicId::fromString((string) Uuid::v7()),
        subjectType: 'application',
        subjectId: 'APP-1001',
        status: WorkflowInstanceStatus::Cancelled,
        cancelledBy: 'user:123',
    ))->toThrow(DomainException::class);
});

it('rejects invalid lifecycle transitions', function (): void {
    $instance = createWorkflowInstance();

    expect(fn () => $instance->complete())
        ->toThrow(DomainException::class);

    $instance->start();
    $instance->complete();

    expect(fn () => $instance->start())
        ->toThrow(DomainException::class);
});

it('rejects an empty business subject reference', function (): void {
    expect(fn () => new WorkflowInstance(
        PublicId::fromString((string) Uuid::v7()),
        PublicId::fromString((string) Uuid::v7()),
        '',
        'APP-1001',
    ))->toThrow(DomainException::class);
});

it('creates an empty execution context by default', function (): void {
    $instance = createWorkflowInstance();

    expect($instance->executionContext())->toBeInstanceOf(ExecutionContext::class)
        ->and($instance->executionContext()->version())->toBe(0)
        ->and($instance->executionContext()->data())->toBe([]);
});

it('updates its execution context with version checking', function (): void {
    $instance = createWorkflowInstance();

    $instance->updateExecutionContext(
        expectedVersion: 0,
        data: [
            'application_status' => 'submitted',
            'region' => 'Chennai',
        ],
    );

    expect($instance->executionContext()->version())->toBe(1)
        ->and($instance->executionContext()->get('application_status'))
        ->toBe('submitted')
        ->and($instance->executionContext()->get('region'))
        ->toBe('Chennai');
});

it('rejects stale execution context updates', function (): void {
    $instance = createWorkflowInstance();

    $instance->updateExecutionContext(
        expectedVersion: 0,
        data: ['status' => 'submitted'],
    );

    expect(fn () => $instance->updateExecutionContext(
        expectedVersion: 0,
        data: ['status' => 'approved'],
    ))->toThrow(DomainException::class);

    expect($instance->executionContext()->get('status'))
        ->toBe('submitted')
        ->and($instance->executionContext()->version())
        ->toBe(1);
});

it('reconstitutes an instance with its execution context', function (): void {
    $id = PublicId::fromString((string) Uuid::v7());
    $versionId = PublicId::fromString((string) Uuid::v7());

    $context = new ExecutionContext(
        version: 3,
        data: ['status' => 'under_review'],
    );

    $instance = WorkflowInstance::reconstitute(
        id: $id,
        workflowVersionId: $versionId,
        subjectType: 'application',
        subjectId: 'APP-1001',
        status: WorkflowInstanceStatus::Running,
        executionContext: $context,
    );

    expect($instance->id()->equals($id))->toBeTrue()
        ->and($instance->status())->toBe(WorkflowInstanceStatus::Running)
        ->and($instance->executionContext()->version())->toBe(3)
        ->and($instance->executionContext()->get('status'))
        ->toBe('under_review');
});

it('enforces the 255-character cancellation actor limit', function (): void {
    $timestamp = new DateTimeImmutable('2026-11-30 10:00:00 UTC');

    $validInstance = createWorkflowInstance();

    $validInstance->cancel(
        $timestamp,
        str_repeat('a', 255),
        'Valid cancellation reason.',
    );

    expect($validInstance->cancelledBy())->toBe(str_repeat('a', 255));

    $invalidInstance = createWorkflowInstance();

    expect(fn () => $invalidInstance->cancel(
        $timestamp,
        str_repeat('a', 256),
        'Valid cancellation reason.',
    ))->toThrow(DomainException::class);

    expect($invalidInstance->status())
        ->toBe(WorkflowInstanceStatus::Pending)
        ->and($invalidInstance->cancelledBy())
        ->toBeNull();
});

it('returns a waiting instance for clarification and resubmits it', function (): void {
    $instance = createWorkflowInstance();
    $instance->start();
    $instance->wait();

    $instance->returnForClarification();
    expect($instance->status())->toBe(WorkflowInstanceStatus::Returned);

    $instance->resubmit();
    expect($instance->status())->toBe(WorkflowInstanceStatus::Waiting);
});

it('returns only a waiting instance for clarification', function (): void {
    $instance = createWorkflowInstance();
    $instance->start();

    expect(fn () => $instance->returnForClarification())
        ->toThrow(DomainException::class);
});

it('resubmits only a returned instance', function (): void {
    $instance = createWorkflowInstance();
    $instance->start();
    $instance->wait();

    expect(fn () => $instance->resubmit())
        ->toThrow(DomainException::class);
});

it('allows a returned instance to be cancelled', function (): void {
    $instance = createWorkflowInstance();
    $instance->start();
    $instance->wait();
    $instance->returnForClarification();

    $instance->cancel(new DateTimeImmutable, 'admin:1', 'Applicant withdrew.');

    expect($instance->status())->toBe(WorkflowInstanceStatus::Cancelled);
});

it('records who started it and refuses a blank starter', function (): void {
    $instance = new WorkflowInstance(
        id: PublicId::fromString('019a0000-0000-7000-8000-000000000970'),
        workflowVersionId: PublicId::fromString('019a0000-0000-7000-8000-000000000971'),
        subjectType: 'application',
        subjectId: '1001',
        startedBy: 'applicant:1',
    );

    expect($instance->startedBy())->toBe('applicant:1')
        ->and(fn () => new WorkflowInstance(
            id: PublicId::fromString('019a0000-0000-7000-8000-000000000972'),
            workflowVersionId: PublicId::fromString('019a0000-0000-7000-8000-000000000971'),
            subjectType: 'application',
            subjectId: '1001',
            startedBy: ' ',
        ))->toThrow(DomainException::class, 'A workflow instance starter cannot be blank.');
});
