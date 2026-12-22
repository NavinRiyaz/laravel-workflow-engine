<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Console;

use Illuminate\Console\Command;
use NavinPrakash\LaravelWorkflow\Infrastructure\Outbox\OutboxRelay;

final class DispatchOutboxCommand extends Command
{
    protected $signature = 'workflow:dispatch-outbox';

    protected $description = 'Deliver pending workflow events from the outbox';

    public function handle(OutboxRelay $relay): int
    {
        $batchSize = (int) config('laravel-workflow.outbox.batch_size', 100);
        $reservationSeconds = (int) config('laravel-workflow.outbox.reservation_seconds', 60);
        $maxAttempts = (int) config('laravel-workflow.outbox.max_attempts', 5);

        $dispatched = 0;
        $failed = 0;

        // Failed messages stay reserved, so this loop always ends.
        do {
            $batch = $relay->relayBatch($batchSize, $reservationSeconds, $maxAttempts);

            $dispatched += $batch['dispatched'];
            $failed += $batch['failed'];
        } while ($batchSize === $batch['dispatched'] + $batch['failed']);

        $this->info(sprintf('Dispatched %d workflow events; %d failed.', $dispatched, $failed));

        $exhausted = $relay->exhaustedCount($maxAttempts);

        if ($exhausted > 0) {
            $this->warn(sprintf('%d outbox messages used all %d attempts and need inspection.', $exhausted, $maxAttempts));
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
