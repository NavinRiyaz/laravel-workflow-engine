<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\View;

use NavinPrakash\LaravelWorkflow\Application\DTOs\HistoryEntry;

/**
 * The wording of the history timeline, the same as the React screen's.
 */
final class HistoryText
{
    /**
     * "send_back" -> "Send back": a readable name for an outcome.
     */
    public static function humanize(string $value): string
    {
        return ucfirst(trim((string) preg_replace('/[_-]+/', ' ', $value)));
    }

    /**
     * What the timeline says about an entry, without the people, or null for
     * technical entries (transitions followed, a task becoming active).
     */
    public static function describe(HistoryEntry $entry): ?string
    {
        $data = $entry->data();
        $text = fn (string $key): string => is_string($data[$key] ?? null) ? $data[$key] : '';

        return match ($entry->type()->value) {
            'workflow.started' => 'Workflow started',
            'human_task.assigned' => 'Task assigned to',
            'human_task.unassigned' => 'No one could be assigned to the task',
            'human_task.voted' => 'Voted '.self::humanize($text('outcome')),
            'human_task.approval_unreachable' => 'Not enough assignees to reach the required approvals',
            'human_task.reassigned' => 'Task reassigned',
            'human_task.delegated' => 'Task delegated',
            'human_task.delegation_revoked' => 'Delegation taken back',
            'human_task.assignee_added' => 'Assignee added:',
            'human_task.assignee_excluded' => $text('rule') === 'exclude_starter'
                ? 'Left out because they started the workflow:'
                : 'Left out because they decided an earlier task:',
            'human_task.completed' => self::humanize($text('outcome')),
            'human_task.returned' => 'Returned for clarification',
            'human_task.resubmitted' => 'Resubmitted',
            'human_task.reminder_due' => 'Reminder sent for the task',
            'human_task.overdue' => 'Task overdue',
            'parallel.joined' => 'Parallel branches joined',
            'workflow.completed' => 'Workflow completed',
            'workflow.failed' => 'Workflow failed',
            'workflow.cancelled' => 'Workflow cancelled',
            default => null,
        };
    }

    /**
     * The people an entry names after its text, e.g. "from user 1 to user 2".
     *
     * @param  callable(string): string  $label
     */
    public static function people(HistoryEntry $entry, callable $label): string
    {
        $data = $entry->data();
        $person = fn (string $key): string => is_string($data[$key] ?? null) ? $label($data[$key]) : '';

        $text = match ($entry->type()->value) {
            'human_task.assigned', 'human_task.assignee_added', 'human_task.assignee_excluded' => ' '.$person('assignee'),
            'human_task.reassigned' => ' from '.$person('from').' to '.$person('to'),
            'human_task.delegated' => ' to '.$person('to'),
            'human_task.delegation_revoked' => ' from '.$person('from'),
            default => '',
        };

        if ($entry->actor() !== null) {
            $text .= ' by '.$label($entry->actor());
        }

        if (is_string($data['on_behalf_of'] ?? null)) {
            $text .= ' on behalf of '.$person('on_behalf_of');
        }

        return $text;
    }
}
