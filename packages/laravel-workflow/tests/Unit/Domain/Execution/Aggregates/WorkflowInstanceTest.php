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

it('allows a pending instance to be cancelled', function (): void {
    $instance = createWorkflowInstance();

    $instance->cancel();

    expect($instance->status())->toBe(WorkflowInstanceStatus::Cancelled);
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
