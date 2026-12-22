<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Application\Contracts\Clock;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowEventType;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Events\WorkflowEvent;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\OutboxMessageModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Outbox\OutboxRelay;

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    $this->clock = new class implements Clock
    {
        public DateTimeImmutable $current;

        public function __construct()
        {
            $this->current = new DateTimeImmutable('2026-12-22T10:00:00+00:00');
        }

        public function now(): DateTimeImmutable
        {
            return $this->current;
        }
    };

    app()->instance(Clock::class, $this->clock);

    $this->delivered = [];

    Event::listen(WorkflowEvent::class, function (WorkflowEvent $event): void {
        $this->delivered[] = $event;
    });
});

/**
 * @param  array<string, mixed>  $attributes
 */
function outboxMessage(array $attributes = []): OutboxMessageModel
{
    $eventId = (string) Str::uuid7();

    return OutboxMessageModel::query()->create($attributes + [
        'public_id' => $eventId,
        'event_type' => 'human_task.completed',
        'payload' => [
            'event_id' => $eventId,
            'event_type' => 'human_task.completed',
            'workflow_instance_id' => (string) Str::uuid7(),
            'node_execution_id' => null,
            'actor' => 'clerk:1',
            'data' => ['outcome' => 'approved'],
            'occurred_at' => '2026-12-22T09:00:00+00:00',
        ],
        'occurred_at' => new DateTimeImmutable('2026-12-22T09:00:00+00:00'),
    ]);
}

function relay(int $batchSize = 100, int $maxAttempts = 5): array
{
    return app(OutboxRelay::class)->relayBatch(
        batchSize: $batchSize,
        reservationSeconds: 60,
        maxAttempts: $maxAttempts,
    );
}

function failListeners(string $message = 'The mail server is down.'): void
{
    Event::listen(WorkflowEvent::class, function () use ($message): void {
        throw new RuntimeException($message);
    });
}

it('delivers pending messages as workflow events and marks them dispatched', function (): void {
    $message = outboxMessage();

    expect(relay())->toBe(['dispatched' => 1, 'failed' => 0]);

    $message->refresh();
    $event = $this->delivered[0];

    expect($this->delivered)->toHaveCount(1)
        ->and($event->id()->toString())->toBe($message->public_id)
        ->and($event->type())->toBe(WorkflowEventType::HumanTaskCompleted)
        ->and($event->actor())->toBe('clerk:1')
        ->and($event->data())->toBe(['outcome' => 'approved'])
        ->and($event->occurredAt()->format(DATE_ATOM))->toBe('2026-12-22T09:00:00+00:00')
        ->and($message->dispatched_at?->format(DATE_ATOM))->toBe('2026-12-22T10:00:00+00:00')
        ->and($message->reserved_until)->toBeNull()
        ->and($message->attempts)->toBe(1);
});

it('delivers messages in the order they were recorded', function (): void {
    $first = outboxMessage();
    $second = outboxMessage();

    relay();

    expect(array_map(fn (WorkflowEvent $event): string => $event->id()->toString(), $this->delivered))
        ->toBe([$first->public_id, $second->public_id]);
});

it('skips dispatched messages and messages reserved by another dispatcher', function (): void {
    outboxMessage(['dispatched_at' => new DateTimeImmutable('2026-12-22T09:30:00+00:00')]);
    outboxMessage(['reserved_until' => new DateTimeImmutable('2026-12-22T10:00:30+00:00')]);
    $expired = outboxMessage(['reserved_until' => new DateTimeImmutable('2026-12-22T09:59:00+00:00')]);

    expect(relay())->toBe(['dispatched' => 1, 'failed' => 0])
        ->and($this->delivered[0]->id()->toString())->toBe($expired->public_id);
});

it('keeps a failed message reserved and retries it after the reservation expires', function (): void {
    $message = outboxMessage();
    failListeners();

    expect(relay())->toBe(['dispatched' => 0, 'failed' => 1]);

    $message->refresh();

    expect($message->dispatched_at)->toBeNull()
        ->and($message->attempts)->toBe(1)
        ->and($message->last_error)->toBe('RuntimeException: The mail server is down.')
        ->and($message->reserved_until?->format(DATE_ATOM))->toBe('2026-12-22T10:01:00+00:00')
        ->and(relay())->toBe(['dispatched' => 0, 'failed' => 0]);

    Event::forget(WorkflowEvent::class);
    $this->clock->current = $this->clock->current->modify('+61 seconds');

    expect(relay())->toBe(['dispatched' => 1, 'failed' => 0])
        ->and($message->refresh()->attempts)->toBe(2)
        ->and($message->last_error)->toBeNull();
});

it('stops retrying a message that used every attempt', function (): void {
    outboxMessage(['attempts' => 2]);
    failListeners();

    relay(maxAttempts: 3);
    $this->clock->current = $this->clock->current->modify('+61 seconds');

    expect(relay(maxAttempts: 3))->toBe(['dispatched' => 0, 'failed' => 0])
        ->and(app(OutboxRelay::class)->exhaustedCount(3))->toBe(1);
});

it('delivers at most one batch at a time', function (): void {
    outboxMessage();
    outboxMessage();
    outboxMessage();

    expect(relay(batchSize: 2))->toBe(['dispatched' => 2, 'failed' => 0])
        ->and(relay(batchSize: 2))->toBe(['dispatched' => 1, 'failed' => 0]);
});

it('shortens long error messages', function (): void {
    $message = outboxMessage();
    failListeners(str_repeat('x', 2000));

    relay();

    expect(mb_strlen((string) $message->refresh()->last_error))->toBe(1000);
});

it('delivers every pending message from the command', function (): void {
    config()->set('laravel-workflow.outbox.batch_size', 2);

    foreach (range(1, 5) as $ignored) {
        outboxMessage();
    }

    $this->artisan('workflow:dispatch-outbox')
        ->expectsOutput('Dispatched 5 workflow events; 0 failed.')
        ->assertSuccessful();

    expect($this->delivered)->toHaveCount(5);
});

it('reports failures and exhausted messages from the command', function (): void {
    config()->set('laravel-workflow.outbox.max_attempts', 1);
    outboxMessage();
    failListeners();

    $this->artisan('workflow:dispatch-outbox')
        ->expectsOutput('Dispatched 0 workflow events; 1 failed.')
        ->expectsOutput('1 outbox messages used all 1 attempts and need inspection.')
        ->assertFailed();
});

it('skips messages another dispatcher has locked', function (): void {
    if ((getenv('WORKFLOW_TEST_DB_CONNECTION') ?: 'sqlite') !== 'pgsql') {
        $this->markTestSkipped('Skipping locked rows requires PostgreSQL row-level locking.');
    }

    $locked = outboxMessage();
    $free = outboxMessage();

    config()->set('database.connections.pgsql_other', config('database.connections.pgsql'));
    $other = DB::connection('pgsql_other');
    $other->beginTransaction();

    try {
        $other->table($locked->getTable())->where('id', $locked->id)->lockForUpdate()->first();

        expect(relay())->toBe(['dispatched' => 1, 'failed' => 0])
            ->and($this->delivered[0]->id()->toString())->toBe($free->public_id);
    } finally {
        $other->rollBack();
        $other->disconnect();
    }
});
