<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Outbox;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use NavinPrakash\LaravelWorkflow\Application\Contracts\Clock;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\WorkflowEventType;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Events\WorkflowEvent;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\OutboxMessageModel;
use Throwable;

/**
 * Delivers committed outbox messages as Laravel events (ADR-073).
 *
 * Delivery is at-least-once: a listener may see the same event twice.
 */
final readonly class OutboxRelay
{
    private const MAX_ERROR_LENGTH = 1000;

    public function __construct(
        private Dispatcher $events,
        private Clock $clock,
    ) {}

    /**
     * Reserve and deliver one batch of pending messages.
     *
     * @return array{dispatched: int, failed: int}
     */
    public function relayBatch(
        int $batchSize,
        int $reservationSeconds,
        int $maxAttempts,
    ): array {
        $result = ['dispatched' => 0, 'failed' => 0];

        // Listeners are host code, so they run after the reservation commits.
        foreach ($this->reserve($batchSize, $reservationSeconds, $maxAttempts) as $message) {
            try {
                $this->events->dispatch($this->toEvent($message));
            } catch (Throwable $exception) {
                // The reservation is kept, so the message is retried once it expires.
                $this->update($message, [
                    'attempts' => $message->attempts + 1,
                    'last_error' => mb_substr(
                        $exception::class.': '.$exception->getMessage(),
                        0,
                        self::MAX_ERROR_LENGTH,
                    ),
                ]);

                $result['failed']++;

                continue;
            }

            $this->update($message, [
                'attempts' => $message->attempts + 1,
                'dispatched_at' => $this->now(),
                'reserved_until' => null,
                'last_error' => null,
            ]);

            $result['dispatched']++;
        }

        return $result;
    }

    /**
     * Messages that used every attempt and need someone to look at them.
     */
    public function exhaustedCount(int $maxAttempts): int
    {
        return OutboxMessageModel::query()
            ->whereNull('dispatched_at')
            ->where('attempts', '>=', $maxAttempts)
            ->count();
    }

    /**
     * @return list<OutboxMessageModel>
     */
    private function reserve(
        int $batchSize,
        int $reservationSeconds,
        int $maxAttempts,
    ): array {
        $now = $this->now();

        return DB::transaction(function () use ($now, $batchSize, $reservationSeconds, $maxAttempts): array {
            // Skip rows another dispatcher is reserving right now.
            $messages = array_values(OutboxMessageModel::query()
                ->whereNull('dispatched_at')
                ->where('attempts', '<', $maxAttempts)
                ->where(fn ($query) => $query
                    ->whereNull('reserved_until')
                    ->orWhere('reserved_until', '<=', $now))
                ->orderBy('id')
                ->limit($batchSize)
                ->lock('for update skip locked')
                ->get()
                ->all());

            if ($messages !== []) {
                OutboxMessageModel::query()
                    ->whereKey(array_map(fn (OutboxMessageModel $message): int => $message->id, $messages))
                    ->update(['reserved_until' => $now->modify("+{$reservationSeconds} seconds")]);
            }

            return $messages;
        });
    }

    private function toEvent(OutboxMessageModel $message): WorkflowEvent
    {
        $payload = $message->payload;

        return new WorkflowEvent(
            id: PublicId::fromString($payload['event_id']),
            workflowInstanceId: PublicId::fromString($payload['workflow_instance_id']),
            type: WorkflowEventType::from($payload['event_type']),
            occurredAt: new DateTimeImmutable($payload['occurred_at']),
            data: $payload['data'],
            actor: $payload['actor'],
            nodeExecutionId: $payload['node_execution_id'] === null
                ? null
                : PublicId::fromString($payload['node_execution_id']),
        );
    }

    /**
     * Write by key: the loaded model does not know about the reservation
     * set by the bulk update, so Eloquent's change tracking would skip it.
     *
     * @param  array<string, mixed>  $values
     */
    private function update(OutboxMessageModel $message, array $values): void
    {
        OutboxMessageModel::query()->whereKey($message->id)->update($values);
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
    }
}
