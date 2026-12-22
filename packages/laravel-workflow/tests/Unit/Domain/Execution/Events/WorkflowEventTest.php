<?php

declare(strict_types=1);

use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowEventType;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Events\WorkflowEvent;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;

function workflowEvent(array $data = []): WorkflowEvent
{
    return new WorkflowEvent(
        id: PublicId::fromString('019a0000-0000-7000-8000-000000000501'),
        workflowInstanceId: PublicId::fromString('019a0000-0000-7000-8000-000000000502'),
        type: WorkflowEventType::HumanTaskCompleted,
        occurredAt: new DateTimeImmutable('2026-12-22T12:00:00+05:30'),
        data: $data,
    );
}

it('stores its occurrence time in UTC', function (): void {
    expect(workflowEvent()->occurredAt()->format(DATE_ATOM))
        ->toBe('2026-12-22T06:30:00+00:00');
});

it('keeps its data', function (): void {
    expect(workflowEvent(['outcome' => 'approved'])->data())
        ->toBe(['outcome' => 'approved']);
});

it('rejects data without string keys', function (): void {
    expect(fn () => workflowEvent(['approved']))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects data that cannot be stored as JSON', function (): void {
    expect(fn () => workflowEvent(['handle' => fopen('php://memory', 'r')]))
        ->toThrow(InvalidArgumentException::class);
});
