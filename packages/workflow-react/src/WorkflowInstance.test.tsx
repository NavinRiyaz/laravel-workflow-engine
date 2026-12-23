import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { instance, json, waitingTask } from './test/fixtures';
import type { HistoryEntry, Instance } from './types';
import { WorkflowInstance } from './WorkflowInstance';

interface Call {
  method: string;
  url: string;
  body: unknown;
}

let calls: Call[];

const started: HistoryEntry = {
  id: 'h1',
  type: 'workflow.started',
  node_execution_id: null,
  actor: null,
  data: {},
  occurred_at: '2026-12-22T10:00:00+00:00',
};

const assigned: HistoryEntry = { ...started, id: 'h2', type: 'human_task.assigned', data: { assignee: '42' } };

/** GETs return the instance and history; POSTs return the given response. */
function stubApi(loaded: Instance, history: HistoryEntry[], post: [number, unknown] = [200, { data: loaded }]): void {
  calls = [];

  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit = {}) => {
    const method = init.method ?? 'GET';
    calls.push({ method, url, body: init.body === undefined ? undefined : JSON.parse(String(init.body)) });

    if (method === 'GET') {
      return json({ data: url.endsWith('/history') ? history : loaded });
    }

    return json(post[1], post[0]);
  }));
}

const button = (name: string) => screen.getByRole('button', { name });

beforeEach(() => {
  vi.stubGlobal('confirm', vi.fn(() => true));
});

afterEach(() => {
  vi.unstubAllGlobals();
});

describe('WorkflowInstance', () => {
  it('shows the record, status, waiting task and readable history', async () => {
    stubApi(instance(), [started, assigned, { ...started, id: 'h3', type: 'transition.followed' }]);

    render(<WorkflowInstance apiBaseUrl="/api" instanceId="instance-1" subjectLabel={(type, id) => `${type} #${id}`} actorLabel={(actor) => `User ${actor}`} />);

    expect(await screen.findByText('application #1001')).toBeDefined();
    expect(screen.getByText('waiting')).toBeDefined();
    expect(screen.getByText('Clerk review')).toBeDefined();
    expect(screen.getByText('Workflow started')).toBeDefined();
    expect(screen.getByText(/Task assigned to/).textContent).toBe('Task assigned to User 42');
    expect(screen.getAllByRole('listitem')).toHaveLength(2);
  });

  it('shows each task of parallel branches with its own buttons', async () => {
    const legal = waitingTask({ node_id: 'legal', title: 'Legal review', outcomes: ['cleared'] });
    const technical = waitingTask({ node_id: 'technical', title: 'Technical review', assigned_to_me: false });
    stubApi(instance({ waiting_tasks: [legal, technical] }), [started, { ...started, id: 'h2', type: 'parallel.joined', actor: null, data: {} }]);
    const user = userEvent.setup();

    render(<WorkflowInstance apiBaseUrl="/api" instanceId="instance-1" />);

    expect(await screen.findByText('Legal review')).toBeDefined();
    expect(screen.getByText('Technical review')).toBeDefined();
    expect(screen.getByText('This task is waiting for someone else.')).toBeDefined();
    expect(screen.getByText('Parallel branches joined')).toBeDefined();

    await user.click(screen.getByRole('button', { name: 'Cleared' }));

    expect(calls.find((call) => call.method === 'POST')).toEqual({ method: 'POST', url: '/api/instances/instance-1/complete', body: { node_id: 'legal', outcome: 'cleared' } });
  });

  it('records an outcome after confirmation and shows the new state', async () => {
    const completed = instance({ status: 'completed', waiting_tasks: [] });
    stubApi(instance(), [started], [200, { data: completed }]);
    const user = userEvent.setup();

    render(<WorkflowInstance apiBaseUrl="/api" instanceId="instance-1" />);
    await user.click(await screen.findByRole('button', { name: 'Approved' }));

    expect(await screen.findByText('completed')).toBeDefined();
    expect(calls.find((call) => call.method === 'POST')).toEqual({ method: 'POST', url: '/api/instances/instance-1/complete', body: { node_id: 'review', outcome: 'approved' } });
    expect(screen.queryByRole('button', { name: 'Approved' })).toBeNull();
    expect(calls.filter((call) => call.url.endsWith('/history'))).toHaveLength(2);
  });

  it('does not record an outcome when the confirmation is declined', async () => {
    vi.stubGlobal('confirm', vi.fn(() => false));
    stubApi(instance(), [started]);
    const user = userEvent.setup();

    render(<WorkflowInstance apiBaseUrl="/api" instanceId="instance-1" />);
    await user.click(await screen.findByRole('button', { name: 'Approved' }));

    expect(calls.some((call) => call.method === 'POST')).toBe(false);
  });

  it('hides the decision buttons from users who are not assigned', async () => {
    stubApi(instance({ waiting_tasks: [waitingTask({ outcomes: ['approved'], assigned_to_me: false })] }), [started]);

    render(<WorkflowInstance apiBaseUrl="/api" instanceId="instance-1" />);

    expect(await screen.findByText('This task is waiting for someone else.')).toBeDefined();
    expect(screen.queryByRole('button', { name: 'Approved' })).toBeNull();
  });

  it('shows approval progress when several assignees must approve', async () => {
    const committee = waitingTask({ title: 'Committee review', outcomes: ['approved'], assignees: ['42', '43'], approvals: { required: 2, received: 1 } });
    stubApi(instance({ waiting_tasks: [committee] }), [started, { ...started, id: 'h2', type: 'human_task.voted', actor: '44', data: { outcome: 'approved' } }]);

    render(<WorkflowInstance apiBaseUrl="/api" instanceId="instance-1" />);

    expect(await screen.findByText('1 of 2 approvals')).toBeDefined();
    expect(screen.getByText(/Voted Approved/).textContent).toBe('Voted Approved by user 44');
  });

  it('returns a task with a reason', async () => {
    stubApi(instance(), [started], [200, { data: instance({ status: 'returned', waiting_tasks: [] }) }]);
    const user = userEvent.setup();

    render(<WorkflowInstance apiBaseUrl="/api" instanceId="instance-1" />);
    await user.click(await screen.findByRole('button', { name: 'Return for clarification' }));

    expect(button('Return').hasAttribute('disabled')).toBe(true);
    await user.type(screen.getByLabelText('Why is it returned?'), 'Attach the site plan.');
    await user.click(button('Return'));

    expect(await screen.findByRole('button', { name: 'Resubmit' })).toBeDefined();
    expect(calls.find((call) => call.method === 'POST')).toEqual({ method: 'POST', url: '/api/instances/instance-1/return', body: { node_id: 'review', reason: 'Attach the site plan.' } });
  });

  it('resubmits a returned workflow', async () => {
    stubApi(instance({ status: 'returned', waiting_tasks: [] }), [started], [200, { data: instance() }]);
    const user = userEvent.setup();

    render(<WorkflowInstance apiBaseUrl="/api" instanceId="instance-1" />);
    await user.click(await screen.findByRole('button', { name: 'Resubmit' }));

    expect(await screen.findByRole('button', { name: 'Approved' })).toBeDefined();
    expect(calls.find((call) => call.method === 'POST')).toEqual({ method: 'POST', url: '/api/instances/instance-1/resubmit', body: undefined });
  });

  it('offers cancelling only when the host allows it, and never for a finished workflow', async () => {
    stubApi(instance(), [started]);
    const { unmount } = render(<WorkflowInstance apiBaseUrl="/api" instanceId="instance-1" />);
    await screen.findByText('Clerk review');
    expect(screen.queryByRole('button', { name: 'Cancel workflow' })).toBeNull();
    unmount();

    stubApi(instance(), [started], [200, { data: instance({ status: 'cancelled', waiting_tasks: [] }) }]);
    const user = userEvent.setup();
    render(<WorkflowInstance apiBaseUrl="/api" instanceId="instance-1" allowCancel />);
    await user.click(await screen.findByRole('button', { name: 'Cancel workflow' }));
    await user.type(screen.getByLabelText('Why is it cancelled?'), 'Withdrawn.');
    await user.click(button('Cancel workflow'));

    expect(await screen.findByText('cancelled')).toBeDefined();
    expect(screen.queryByRole('button', { name: 'Cancel workflow' })).toBeNull();
    expect(calls.find((call) => call.method === 'POST')?.body).toEqual({ reason: 'Withdrawn.' });
  });

  it('shows the backend message when an action is refused', async () => {
    stubApi(instance(), [started], [409, { detail: 'The task is no longer waiting.', code: 'task_not_waiting' }]);
    const user = userEvent.setup();

    render(<WorkflowInstance apiBaseUrl="/api" instanceId="instance-1" />);
    await user.click(await screen.findByRole('button', { name: 'Rejected' }));

    expect((await screen.findByRole('alert')).textContent).toBe('The task is no longer waiting.');
    expect(button('Rejected')).toBeDefined();
  });

  it('shows the backend message when the workflow cannot be loaded', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => json({ detail: 'This action is unauthorized.', code: 'forbidden' }, 403)));

    render(<WorkflowInstance apiBaseUrl="/api" instanceId="instance-1" />);

    expect((await screen.findByRole('alert')).textContent).toBe('This action is unauthorized.');
  });

  it('delegates the task to a colleague with a reason', async () => {
    stubApi(instance(), [started], [200, { data: instance({ waiting_tasks: [waitingTask({ assignees: ['7'], assigned_to_me: false, delegated_by_me: true })] }) }]);
    const user = userEvent.setup();

    render(<WorkflowInstance apiBaseUrl="/api" instanceId="instance-1" />);
    await user.click(await screen.findByRole('button', { name: 'Delegate' }));
    expect(button('Delegate').hasAttribute('disabled')).toBe(true);
    expect(screen.queryByRole('button', { name: 'Approved' })).toBeNull();
    await user.type(screen.getByLabelText('Delegate to (user ID)'), '7');
    await user.type(screen.getByLabelText('Why are you delegating it?'), 'On leave');
    await user.click(button('Delegate'));

    expect(calls.find((call) => call.method === 'POST')).toEqual({ method: 'POST', url: '/api/instances/instance-1/delegate', body: { node_id: 'review', to: '7', reason: 'On leave' } });
    expect(await screen.findByText('You delegated this task.')).toBeDefined();
  });

  it('takes a delegated task back', async () => {
    stubApi(instance({ waiting_tasks: [waitingTask({ assignees: ['7'], assigned_to_me: false, delegated_by_me: true })] }), [started]);
    const user = userEvent.setup();

    render(<WorkflowInstance apiBaseUrl="/api" instanceId="instance-1" />);
    await user.click(await screen.findByRole('button', { name: 'Take back' }));

    expect(calls.find((call) => call.method === 'POST')?.url).toBe('/api/instances/instance-1/take-back');
  });

  it('shows a delegate whom they act for and does not let them delegate again', async () => {
    stubApi(instance({ waiting_tasks: [waitingTask({ assignees: ['7'], on_behalf_of: '42' })] }), [started]);

    render(<WorkflowInstance apiBaseUrl="/api" instanceId="instance-1" />);

    expect(await screen.findByText('On behalf of user 42')).toBeDefined();
    expect(screen.queryByRole('button', { name: 'Delegate' })).toBeNull();
  });

  it('lets an administrator reassign the task from a current assignee', async () => {
    stubApi(instance({ waiting_tasks: [waitingTask({ assignees: ['42', '43'], assigned_to_me: false })] }), [started]);
    const user = userEvent.setup();

    render(<WorkflowInstance apiBaseUrl="/api" instanceId="instance-1" allowReassign />);
    await user.click(await screen.findByRole('button', { name: 'Reassign' }));
    await user.selectOptions(screen.getByLabelText('Reassign from'), '43');
    await user.type(screen.getByLabelText('Reassign to (user ID)'), '9');
    await user.type(screen.getByLabelText('Why is it reassigned?'), 'On leave');
    await user.click(button('Reassign'));

    expect(calls.find((call) => call.method === 'POST')).toEqual({ method: 'POST', url: '/api/instances/instance-1/reassign', body: { node_id: 'review', from: '43', to: '9', reason: 'On leave' } });
  });

  it('hides the administrator actions unless allowed', async () => {
    stubApi(instance(), [started]);

    render(<WorkflowInstance apiBaseUrl="/api" instanceId="instance-1" />);

    await screen.findByRole('button', { name: 'Delegate' });
    expect(screen.queryByRole('button', { name: 'Reassign' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Add assignee' })).toBeNull();
  });

  it('describes moves and decisions made on behalf of someone', async () => {
    stubApi(instance(), [
      { ...started, id: 'h2', type: 'human_task.delegated', actor: '42', data: { from: '42', to: '7', reason: 'On leave' } },
      { ...started, id: 'h3', type: 'human_task.reassigned', actor: '1', data: { from: '43', to: '9', reason: 'Moved team' } },
      { ...started, id: 'h4', type: 'human_task.voted', actor: '7', data: { outcome: 'approved', on_behalf_of: '42' } },
    ]);

    render(<WorkflowInstance apiBaseUrl="/api" instanceId="instance-1" />);

    expect((await screen.findByText(/Task delegated/)).textContent).toBe('Task delegated to user 7 by user 42');
    expect(screen.getByText(/Task reassigned/).textContent).toBe('Task reassigned from user 43 to user 9 by user 1');
    expect(screen.getByText(/Voted Approved/).textContent).toBe('Voted Approved by user 7 on behalf of user 42');
  });
});
