<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Infrastructure\Console;

use Illuminate\Console\Command;
use NavinPrakash\LaravelWorkflow\Application\Contracts\Clock;
use NavinPrakash\LaravelWorkflow\Application\Exceptions\ExecutionConcurrencyException;
use NavinPrakash\LaravelWorkflow\Application\Services\WorkflowExecutionService;
use NavinPrakash\LaravelWorkflow\Domain\Execution\Enums\NodeExecutionStatus;
use NavinPrakash\LaravelWorkflow\Domain\Shared\ValueObjects\PublicId;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\NodeExecutionModel;
use NavinPrakash\LaravelWorkflow\Infrastructure\Database\Eloquent\Models\WorkflowInstanceModel;

/**
 * Record reminders and overdue human tasks whose time has passed (ADR-086).
 * Schedule it every minute; each event is recorded once.
 */
final class CheckDeadlinesCommand extends Command
{
    protected $signature = 'workflow:check-deadlines';

    protected $description = 'Record reminders and overdue events for waiting human tasks';

    public function handle(WorkflowExecutionService $executions, Clock $clock): int
    {
        $now = $clock->now();
        $checked = 0;
        $skipped = 0;

        foreach ($this->instancesWithDueTasks($now) as $instanceId) {
            try {
                $executions->recordDueDeadlines(PublicId::fromString($instanceId));
                $checked++;
            } catch (ExecutionConcurrencyException) {
                // Someone changed the workflow meanwhile; the next run tries again.
                $skipped++;
            }
        }

        $this->info(sprintf('Checked deadlines of %d workflows; %d changed meanwhile and wait for the next run.', $checked, $skipped));

        return self::SUCCESS;
    }

    /**
     * @return list<string> Public IDs of instances with a reminder or due time that passed.
     */
    private function instancesWithDueTasks(\DateTimeImmutable $now): array
    {
        $executions = (new NodeExecutionModel)->getTable();
        $instances = (new WorkflowInstanceModel)->getTable();

        /** @var list<string> */
        return NodeExecutionModel::query()
            ->join($instances, "{$instances}.id", '=', "{$executions}.workflow_instance_id")
            ->where("{$executions}.status", NodeExecutionStatus::Waiting->value)
            ->where(fn ($query) => $query
                ->where(fn ($due) => $due->whereNull("{$executions}.reminded_at")->where("{$executions}.remind_at", '<=', $now))
                ->orWhere(fn ($due) => $due->whereNull("{$executions}.overdue_at")->where("{$executions}.due_at", '<=', $now)))
            ->distinct()
            ->pluck("{$instances}.public_id")
            ->map(fn (mixed $id): string => (string) $id)
            ->values()
            ->all();
    }
}
