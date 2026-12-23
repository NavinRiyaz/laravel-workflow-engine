<?php

declare(strict_types=1);

namespace NavinPrakash\LaravelWorkflow\Domain\Execution\Enums;

/**
 * Workflow events recorded in history and the outbox (ADR-035, ADR-066).
 *
 * Values are stable identifiers stored in the database; never rename them.
 */
enum WorkflowEventType: string
{
    case WorkflowStarted = 'workflow.started';
    case WorkflowCompleted = 'workflow.completed';
    case WorkflowFailed = 'workflow.failed';
    case WorkflowCancelled = 'workflow.cancelled';
    case HumanTaskWaiting = 'human_task.waiting';
    case HumanTaskAssigned = 'human_task.assigned';
    case HumanTaskUnassigned = 'human_task.unassigned';
    case HumanTaskVoted = 'human_task.voted';
    case HumanTaskApprovalUnreachable = 'human_task.approval_unreachable';
    case HumanTaskReassigned = 'human_task.reassigned';
    case HumanTaskDelegated = 'human_task.delegated';
    case HumanTaskDelegationRevoked = 'human_task.delegation_revoked';
    case HumanTaskAssigneeAdded = 'human_task.assignee_added';
    case HumanTaskAssigneeExcluded = 'human_task.assignee_excluded';
    case HumanTaskCompleted = 'human_task.completed';
    case HumanTaskReturned = 'human_task.returned';
    case HumanTaskResubmitted = 'human_task.resubmitted';
    case HumanTaskReminderDue = 'human_task.reminder_due';
    case HumanTaskOverdue = 'human_task.overdue';
    case TransitionFollowed = 'transition.followed';
    case ParallelJoined = 'parallel.joined';
}
