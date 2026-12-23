import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { json, task } from './test/fixtures';
import { TaskInbox } from './TaskInbox';
import type { Task } from './types';

function stubTasks(...pages: Array<{ data: Task[]; meta: { next_cursor: string | null } } | [number, unknown]>) {
  const fetchMock = vi.fn(async () => {
    const page = pages.shift();

    return Array.isArray(page) ? json(page[1], page[0]) : json(page);
  });
  vi.stubGlobal('fetch', fetchMock);

  return fetchMock;
}

afterEach(() => {
  vi.unstubAllGlobals();
});

describe('TaskInbox', () => {
  it('lists the waiting tasks with their title and record, and opens one', async () => {
    stubTasks({ data: [task(), task({ id: 'assignment-2', instance_id: 'instance-2', title: null, subject_id: '1002' })], meta: { next_cursor: null } });
    const onOpen = vi.fn();
    const user = userEvent.setup();

    render(<TaskInbox apiBaseUrl="/api" onOpen={onOpen} subjectLabel={(type, id) => `${type} #${id}`} />);

    expect(await screen.findByText('Clerk review')).toBeDefined();
    expect(screen.getByText('application #1001')).toBeDefined();
    expect(screen.getByRole('button', { name: 'Task' })).toBeDefined();
    expect(screen.getByText('application #1002')).toBeDefined();

    await user.click(screen.getByRole('button', { name: 'Clerk review' }));

    expect(onOpen).toHaveBeenCalledWith(task());
  });

  it('shows whom a delegated task is handled for', async () => {
    stubTasks({ data: [task({ on_behalf_of: '42' })], meta: { next_cursor: null } });

    render(<TaskInbox apiBaseUrl="/api" onOpen={vi.fn()} actorLabel={(actor) => `User ${actor}`} />);

    expect(await screen.findByText('on behalf of User 42')).toBeDefined();
  });

  it('shows when each task is due, and which are overdue', async () => {
    stubTasks({
      data: [task({ due_at: '2999-01-01T09:00:00+00:00' }), task({ id: 'assignment-2', title: 'Late review', due_at: '2000-01-01T09:00:00+00:00' })],
      meta: { next_cursor: null },
    });

    const { container } = render(<TaskInbox apiBaseUrl="/api" onOpen={vi.fn()} />);
    await screen.findByText('Late review');

    expect(container.querySelector('time[datetime="2999-01-01T09:00:00+00:00"]')?.parentElement?.className).toBe('wfr-meta');
    expect(container.querySelector('.wfr-overdue')?.textContent).toMatch(/^Overdue since /);
  });

  it('says so when no task is waiting', async () => {
    stubTasks({ data: [], meta: { next_cursor: null } });

    render(<TaskInbox apiBaseUrl="/api" onOpen={vi.fn()} />);

    expect(await screen.findByText('No tasks are waiting for you.')).toBeDefined();
  });

  it('loads the next page on request', async () => {
    const fetchMock = stubTasks(
      { data: [task()], meta: { next_cursor: 'assignment-1' } },
      { data: [task({ id: 'assignment-2', title: 'Director review' })], meta: { next_cursor: null } },
    );
    const user = userEvent.setup();

    render(<TaskInbox apiBaseUrl="/api" onOpen={vi.fn()} />);
    await user.click(await screen.findByRole('button', { name: 'Load more' }));

    expect(await screen.findByText('Director review')).toBeDefined();
    expect(screen.getByText('Clerk review')).toBeDefined();
    expect(screen.queryByRole('button', { name: 'Load more' })).toBeNull();
    expect(fetchMock.mock.calls[1]).toEqual(['/api/tasks?after=assignment-1', expect.anything()]);
  });

  it('shows the backend message when the list cannot be loaded', async () => {
    stubTasks([401, { detail: 'Unauthenticated.', code: 'unauthenticated' }]);

    render(<TaskInbox apiBaseUrl="/api" onOpen={vi.fn()} />);

    expect((await screen.findByRole('alert')).textContent).toBe('Unauthenticated.');
  });
});
