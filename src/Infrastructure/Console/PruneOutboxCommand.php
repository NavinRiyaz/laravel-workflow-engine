<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Console;

use Illuminate\Console\Command;
use NavinPrakash\LaravelWorkflow\Application\Contracts\Clock;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\OutboxMessageModel;

/**
 * Delete delivered outbox messages after the configured number of days
 * (ADR-086). Undelivered messages and the history are never deleted.
 */
final class PruneOutboxCommand extends Command
{
    private const BATCH = 1000;

    protected $signature = 'workflow:prune-outbox';

    protected $description = 'Delete delivered workflow outbox messages older than outbox.prune_after_days';

    public function handle(Clock $clock): int
    {
        $days = (int) config('laravel-workflow.outbox.prune_after_days', 30);

        if ($days < 1) {
            $this->error('outbox.prune_after_days must be at least 1.');

            return self::FAILURE;
        }

        $before = $clock->now()->modify("-{$days} days");
        $deleted = 0;

        // Small batches keep each delete short.
        do {
            $ids = OutboxMessageModel::query()
                ->whereNotNull('dispatched_at')
                ->where('dispatched_at', '<', $before)
                ->orderBy('id')
                ->limit(self::BATCH)
                ->pluck('id');

            $deleted += OutboxMessageModel::query()->whereIn('id', $ids)->delete();
        } while ($ids->count() === self::BATCH);

        $this->info(sprintf('Deleted %d delivered outbox messages older than %d days.', $deleted, $days));

        return self::SUCCESS;
    }
}
