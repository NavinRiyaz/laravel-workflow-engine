import type { Instance, Task, WaitingTask } from '../types';

export function task(overrides: Partial<Task> = {}): Task {
  return {
    id: 'assignment-1',
    instance_id: 'instance-1',
    node_id: 'review',
    title: 'Clerk review',
    subject_type: 'application',
    subject_id: '1001',
    outcomes: ['approved', 'rejected'],
    assigned_at: '2026-12-22T10:00:00+00:00',
    on_behalf_of: null,
    due_at: null,
    ...overrides,
  };
}

export function instance(overrides: Partial<Instance> = {}): Instance {
  return {
    id: 'instance-1',
    workflow_key: 'licence_application',
    version_number: 1,
    subject_type: 'application',
    subject_id: '1001',
    status: 'waiting',
    waiting_tasks: [waitingTask()],
    started_at: '2026-12-22T10:00:00+00:00',
    updated_at: '2026-12-22T10:00:00+00:00',
    ...overrides,
  };
}

export function waitingTask(overrides: Partial<WaitingTask> = {}): WaitingTask {
  return {
    node_id: 'review',
    title: 'Clerk review',
    outcomes: ['approved', 'rejected'],
    assignees: ['42'],
    assigned_to_me: true,
    approvals: null,
    on_behalf_of: null,
    delegated_by_me: false,
    due_at: null,
    ...overrides,
  };
}

/** A JSON response, created fresh for every call. */
export function json(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), { status });
}
