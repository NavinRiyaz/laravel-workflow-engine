<?php

declare(strict_types=1);

use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use NavinPrakash\LaravelWorkflow\Application\Contracts\Clock;
use NavinPrakash\LaravelWorkflow\Application\Contracts\TaskInbox;
use NavinPrakash\LaravelWorkflow\Application\Contracts\WorkflowInstanceReader;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\InvalidWorkflowGraph;
use NavinPrakash\LaravelWorkflow\Application\Services\WorkflowExecutionService;
use NavinPrakash\LaravelWorkflow\Application\UseCases\CreateDraftVersion;
use NavinPrakash\LaravelWorkflow\Application\UseCases\CreateWorkflowDefinition;
use NavinPrakash\LaravelWorkflow\Application\UseCases\PublishWorkflowVersion;
use NavinPrakash\LaravelWorkflow\Application\UseCases\SaveDraftGraph;
use NavinPrakash\LaravelWorkflow\Application\UseCases\StartWorkflow;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\OutboxMessageModel;

beforeEach(function (): void {
    Artisan::call('migrate:fresh', ['--force' => true]);

    $this->clock = new class implements Clock
    {
        public DateTimeImmutable $current;

        public function __construct()
        {
            $this->current = new DateTimeImmutable('2026-12-24T09:00:00+00:00');
        }

        public function now(): DateTimeImmutable
        {
            return $this->current;
        }

        public function advance(string $modifier): void
        {
            $this->current = $this->current->modify($modifier);
        }
    };
    app()->instance(Clock::class, $this->clock);
});

/**
 * Publish the designer graph with a deadline on its "Clerk review" task
 * (assigned to user 42) and start it.
 *
 * @param  array<string, mixed>  $deadline
 */
function startTaskWithDeadline(array $deadline): PublicId
{
    $graph = designerGraph();
    $graph['nodes'][1]['configuration']['deadline'] = $deadline;

    app(CreateWorkflowDefinition::class)->execute('permit', 'Permit');
    $draft = app(CreateDraftVersion::class)->execute('permit');
    app(SaveDraftGraph::class)->execute($draft->id(), 0, $graph);
    app(PublishWorkflowVersion::class)->execute($draft->id());

    return app(StartWorkflow::class)->execute('permit', 'application', '1001')->instance()->id();
}

/**
 * @return list<string>
 */
function deadlineEvents(PublicId $instanceId): array
{
    return array_values(array_filter(
        array_map(fn ($entry): string => $entry->type()->value, app(WorkflowInstanceReader::class)->history($instanceId)),
        fn (string $type): bool => in_array($type, ['human_task.reminder_due', 'human_task.overdue'], true),
    ));
}

it('gives a waiting task its due time and shows it in the inbox and the API', function (): void {
    $instanceId = startTaskWithDeadline(['due' => 'P3D', 'remind' => 'P2D']);

    expect(app(TaskInbox::class)->openTasksFor('42')[0]->dueAt()?->format(DATE_ATOM))->toBe('2026-12-27T09:00:00+00:00')
        ->and(app(WorkflowInstanceReader::class)->find($instanceId)->waitingTasks()[0]->dueAt?->format(DATE_ATOM))->toBe('2026-12-27T09:00:00+00:00');

    allowWorkflowAbilities('workflow.inspect');
    $this->actingAs((new User)->forceFill(['id' => 42]));

    $this->getJson(API.'/instances/'.$instanceId->toString())->assertJsonPath('data.waiting_tasks.0.due_at', '2026-12-27T09:00:00+00:00');
    $this->getJson(API.'/tasks')->assertJsonPath('data.0.due_at', '2026-12-27T09:00:00+00:00');
});

it('records a reminder and then the overdue task once each', function (): void {
    $instanceId = startTaskWithDeadline(['due' => 'P3D', 'remind' => 'P2D']);

    $this->artisan('workflow:check-deadlines')->assertSuccessful();
    expect(deadlineEvents($instanceId))->toBe([]);

    $this->clock->advance('+2 days');
    $this->artisan('workflow:check-deadlines')->assertSuccessful();
    $this->artisan('workflow:check-deadlines')->assertSuccessful();

    expect(deadlineEvents($instanceId))->toBe(['human_task.reminder_due'])
        ->and(lastEventData($instanceId, 'human_task.reminder_due'))->toMatchArray([
            'due_at' => '2026-12-27T09:00:00+00:00',
            'assignees' => ['42'],
        ]);

    $this->clock->advance('+1 day');
    $this->artisan('workflow:check-deadlines')->assertSuccessful();
    $this->artisan('workflow:check-deadlines')->assertSuccessful();

    expect(deadlineEvents($instanceId))->toBe(['human_task.reminder_due', 'human_task.overdue'])
        ->and(OutboxMessageModel::query()->where('event_type', 'human_task.overdue')->count())->toBe(1);
});

it('records both at once when the reminder was missed', function (): void {
    $instanceId = startTaskWithDeadline(['due' => 'PT4H', 'remind' => 'PT2H']);
    $this->clock->advance('+5 hours');

    app(WorkflowExecutionService::class)->recordDueDeadlines($instanceId);

    expect(deadlineEvents($instanceId))->toBe(['human_task.reminder_due', 'human_task.overdue']);
});

it('records nothing for a task decided in time', function (): void {
    $instanceId = startTaskWithDeadline(['due' => 'P1D']);
    app(WorkflowExecutionService::class)->completeHumanTask($instanceId, 'approved', '42');
    $this->clock->advance('+2 days');

    $this->artisan('workflow:check-deadlines')->assertSuccessful();

    expect(deadlineEvents($instanceId))->toBe([]);
});

it('gives a resubmitted task a fresh deadline', function (): void {
    $instanceId = startTaskWithDeadline(['due' => 'P1D']);
    $service = app(WorkflowExecutionService::class);
    $service->returnForClarification($instanceId, '42', 'Attach the site plan.');
    $this->clock->advance('+2 days');

    $service->resubmit($instanceId, 'applicant:1');
    $this->artisan('workflow:check-deadlines')->assertSuccessful();

    expect(app(WorkflowInstanceReader::class)->find($instanceId)->waitingTasks()[0]->dueAt?->format(DATE_ATOM))->toBe('2026-12-27T09:00:00+00:00')
        ->and(deadlineEvents($instanceId))->toBe([]);
});

it('rejects a malformed deadline at publication', function (array $deadline, string $message): void {
    expect(fn () => startTaskWithDeadline($deadline))->toThrow(InvalidWorkflowGraph::class, $message);
})->with([
    'not a duration' => [['due' => '3 days'], 'A human task deadline uses ISO 8601 durations such as PT4H or P3D.'],
    'zero' => [['due' => 'PT0H'], 'A human task deadline uses ISO 8601 durations such as PT4H or P3D.'],
    'without due' => [['remind' => 'P1D'], 'A human task deadline needs "due" and may have "remind".'],
    'unknown key' => [['due' => 'P1D', 'escalate' => 'P2D'], 'A human task deadline needs "due" and may have "remind".'],
    'reminder after due' => [['due' => 'P1D', 'remind' => 'P2D'], 'A human task reminder must come before the task is due.'],
]);

it('deletes only delivered outbox messages older than the configured days', function (): void {
    $message = fn (?string $dispatchedAt): OutboxMessageModel => OutboxMessageModel::query()->create([
        'public_id' => (string) Str::uuid7(),
        'event_type' => 'workflow.started',
        'payload' => [],
        'occurred_at' => new DateTimeImmutable('2026-10-01T00:00:00+00:00'),
        'dispatched_at' => $dispatchedAt === null ? null : new DateTimeImmutable($dispatchedAt),
    ]);
    $old = $message('2026-11-01T00:00:00+00:00');
    $recent = $message('2026-12-20T00:00:00+00:00');
    $undelivered = $message(null);

    $this->artisan('workflow:prune-outbox')
        ->expectsOutput('Deleted 1 delivered outbox messages older than 30 days.')
        ->assertSuccessful();

    expect(OutboxMessageModel::query()->pluck('id')->all())->toEqualCanonicalizing([$recent->id, $undelivered->id])
        ->and(OutboxMessageModel::query()->find($old->id))->toBeNull();
});

it('refuses to prune with fewer than one day', function (): void {
    config(['laravel-workflow.outbox.prune_after_days' => 0]);

    $this->artisan('workflow:prune-outbox')->assertFailed();
});

it('rejects a deadline on a node that is not a human task', function (): void {
    $graph = designerGraph();
    $graph['nodes'][2]['configuration'] = ['deadline' => ['due' => 'P1D']];

    app(CreateWorkflowDefinition::class)->execute('permit', 'Permit');
    $draft = app(CreateDraftVersion::class)->execute('permit');
    app(SaveDraftGraph::class)->execute($draft->id(), 0, $graph);

    expect(fn () => app(PublishWorkflowVersion::class)->execute($draft->id()))
        ->toThrow(InvalidWorkflowGraph::class, 'Only human tasks can have a deadline.');
});

it('shows the due time in the Blade components, and overdue once it has passed', function (): void {
    allowWorkflowAbilities('workflow.inspect');
    $instanceId = startTaskWithDeadline(['due' => 'P1D']);
    $this->actingAs((new User)->forceFill(['id' => 42]));

    $this->blade('<x-workflow::task-inbox />')
        ->assertSee('Due')
        ->assertSee('2026-12-25 09:00 UTC')
        ->assertDontSee('Overdue since');

    $this->clock->advance('+2 days');

    $this->blade('<x-workflow::instance :id="$id" />', ['id' => $instanceId->toString()])
        ->assertSee('Overdue since')
        ->assertSee('class="wfb-overdue"', false);
});
