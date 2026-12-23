import type { HistoryEntry } from './types';

/** "send_back" -> "Send back": a readable name for an outcome. */
export function humanize(value: string): string {
  const words = value.replace(/[_-]+/g, ' ').trim();

  return words.charAt(0).toUpperCase() + words.slice(1);
}

/**
 * What the timeline says about an entry, without the actor, or null for
 * technical entries (transitions followed, a task becoming active).
 */
export function describe(entry: HistoryEntry): string | null {
  const text = (key: string): string => (typeof entry.data[key] === 'string' ? entry.data[key] : '');

  switch (entry.type) {
    case 'workflow.started':
      return 'Workflow started';
    case 'human_task.assigned':
      return 'Task assigned to';
    case 'human_task.unassigned':
      return 'No one could be assigned to the task';
    case 'human_task.voted':
      return `Voted ${humanize(text('outcome'))}`;
    case 'human_task.approval_unreachable':
      return 'Not enough assignees to reach the required approvals';
    case 'human_task.reassigned':
      return 'Task reassigned';
    case 'human_task.delegated':
      return 'Task delegated';
    case 'human_task.delegation_revoked':
      return 'Delegation taken back';
    case 'human_task.assignee_added':
      return 'Assignee added:';
    case 'human_task.assignee_excluded':
      return text('rule') === 'exclude_starter' ? 'Left out because they started the workflow:' : 'Left out because they decided an earlier task:';
    case 'human_task.completed':
      return humanize(text('outcome'));
    case 'human_task.returned':
      return 'Returned for clarification';
    case 'human_task.resubmitted':
      return 'Resubmitted';
    case 'human_task.reminder_due':
      return 'Reminder sent for the task';
    case 'human_task.overdue':
      return 'Task overdue';
    case 'parallel.joined':
      return 'Parallel branches joined';
    case 'workflow.completed':
      return 'Workflow completed';
    case 'workflow.failed':
      return 'Workflow failed';
    case 'workflow.cancelled':
      return 'Workflow cancelled';
    default:
      return null;
  }
}
