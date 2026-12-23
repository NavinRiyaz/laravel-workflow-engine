/** JSON shapes of the package REST API (ADR-078, ADR-080). */

export type InstanceStatus = 'pending' | 'running' | 'waiting' | 'returned' | 'completed' | 'failed' | 'cancelled';

/** A human task waiting for the logged-in user. */
export interface Task {
  /** The assignment ID; also the cursor for the next page. */
  id: string;
  instance_id: string;
  node_id: string;
  title: string | null;
  subject_type: string;
  subject_id: string;
  outcomes: string[];
  assigned_at: string;
  /** The assignee this task's delegate (the logged-in user) acts for, or null. */
  on_behalf_of: string | null;
  /** When the task is due (ADR-086), or null without a deadline. */
  due_at: string | null;
}

export interface WaitingTask {
  node_id: string;
  title: string | null;
  outcomes: string[];
  assignees: string[];
  /** Whether the logged-in user may decide this task. */
  assigned_to_me: boolean;
  /** Votes so far, when several assignees must approve; otherwise null. */
  approvals: { required: number; received: number } | null;
  /** The assignee the logged-in user acts for as their delegate, or null. */
  on_behalf_of: string | null;
  /** Whether the logged-in user delegated this task and can take it back. */
  delegated_by_me: boolean;
  /** When the task is due (ADR-086), or null without a deadline. */
  due_at: string | null;
}

export interface Instance {
  id: string;
  workflow_key: string;
  version_number: number;
  subject_type: string;
  subject_id: string;
  status: InstanceStatus;
  /** The tasks the workflow waits at; several while parallel branches wait. */
  waiting_tasks: WaitingTask[];
  started_at: string;
  updated_at: string;
}

/** One entry of an instance's audit trail (ADR-072). */
export interface HistoryEntry {
  id: string;
  type: string;
  node_execution_id: string | null;
  actor: string | null;
  data: Record<string, unknown>;
  occurred_at: string;
}

export interface Page<T> {
  items: T[];
  nextCursor: string | null;
}

/** RFC 9457 Problem Details, as the API returns errors. */
export interface Problem {
  title: string;
  status: number;
  detail: string;
  code: string;
  correlation_id?: string;
  errors?: Record<string, string[]>;
}
