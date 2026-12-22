import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { emptyLayout, reviewVersion } from './test/fixtures';
import { WorkflowDesigner } from './WorkflowDesigner';

type Reply = [status: number, body: unknown];

interface Call {
  method: string;
  url: string;
  body: unknown;
}

let calls: Call[];

const licence = { id: 'w1', key: 'licence_application', name: 'Licence application', status: 'active' };
const permit = { id: 'w2', key: 'building_permit', name: 'Building permit', status: 'active' };
const versionSummary = (number: number, status: string, id: string) => ({
  id,
  number,
  status,
  revision: 0,
  created_at: '2026-12-01T10:00:00+00:00',
  updated_at: '2026-12-02T10:00:00+00:00',
});

/** Replies by "METHOD url"; unknown requests fail loudly. */
function stubApi(replies: Record<string, Reply>): void {
  calls = [];

  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit = {}) => {
    const method = init.method ?? 'GET';
    calls.push({ method, url, body: init.body === undefined ? undefined : JSON.parse(String(init.body)) });
    const [status, body] = replies[`${method} ${url}`] ?? [500, { detail: `Unexpected ${method} ${url}`, code: 'test_error' }];

    return new Response(JSON.stringify(body), { status });
  }));
}

afterEach(() => {
  vi.unstubAllGlobals();
});

describe('WorkflowDesigner', () => {
  it('lists workflows and loads more with the cursor', async () => {
    stubApi({
      'GET /api/workflows': [200, { data: [licence], meta: { next_cursor: 'w1' } }],
      'GET /api/workflows?after=w1': [200, { data: [permit], meta: { next_cursor: null } }],
    });
    const user = userEvent.setup();
    render(<WorkflowDesigner apiBaseUrl="/api" />);

    expect(await screen.findByRole('button', { name: 'Licence application' })).toBeDefined();
    await user.click(screen.getByRole('button', { name: 'Load more' }));

    expect(await screen.findByRole('button', { name: 'Building permit' })).toBeDefined();
    expect(screen.queryByRole('button', { name: 'Load more' })).toBeNull();
  });

  it('creates a workflow with a suggested key and opens its versions', async () => {
    stubApi({
      'GET /api/workflows': [200, { data: [], meta: { next_cursor: null } }],
      'POST /api/workflows': [201, { data: licence }],
      'GET /api/workflows/licence_application/versions': [200, { data: [] }],
    });
    const user = userEvent.setup();
    render(<WorkflowDesigner apiBaseUrl="/api" />);

    expect(await screen.findByText('No workflows yet. Create the first one.')).toBeDefined();
    await user.click(screen.getByRole('button', { name: 'New workflow' }));
    const form = screen.getByRole('form', { name: 'New workflow' });
    await user.type(within(form).getByLabelText('Name'), 'Licence application');

    expect(within(form).getByLabelText('Key')).toHaveProperty('value', 'licence_application');

    await user.click(within(form).getByRole('button', { name: 'Create' }));

    expect(await screen.findByText('No versions yet. Create the first draft.')).toBeDefined();
    expect(calls.find((call) => call.method === 'POST')?.body).toEqual({ key: 'licence_application', name: 'Licence application' });
  });

  it('keeps a key the user typed when the name changes', async () => {
    stubApi({ 'GET /api/workflows': [200, { data: [], meta: { next_cursor: null } }] });
    const user = userEvent.setup();
    render(<WorkflowDesigner apiBaseUrl="/api" />);

    await user.click(await screen.findByRole('button', { name: 'New workflow' }));
    await user.type(screen.getByLabelText('Key'), 'licence');
    await user.type(screen.getByLabelText('Name'), 'Licence application');

    expect(screen.getByLabelText('Key')).toHaveProperty('value', 'licence');
  });

  it('shows the backend message when the key is taken', async () => {
    stubApi({
      'GET /api/workflows': [200, { data: [licence], meta: { next_cursor: null } }],
      'POST /api/workflows': [409, { detail: 'The workflow key [licence_application] is already taken.', code: 'workflow_key_taken' }],
    });
    const user = userEvent.setup();
    render(<WorkflowDesigner apiBaseUrl="/api" />);

    await user.click(await screen.findByRole('button', { name: 'New workflow' }));
    await user.type(screen.getByLabelText('Name'), 'Licence application');
    await user.click(screen.getByRole('button', { name: 'Create' }));

    expect((await screen.findByRole('alert')).textContent).toBe('The workflow key [licence_application] is already taken.');
  });

  it('shows field messages from a validation error', async () => {
    stubApi({
      'GET /api/workflows': [200, { data: [], meta: { next_cursor: null } }],
      'POST /api/workflows': [422, { detail: 'The given data was invalid.', code: 'validation_failed', errors: { key: ['The key field format is invalid.'] } }],
    });
    const user = userEvent.setup();
    render(<WorkflowDesigner apiBaseUrl="/api" />);

    await user.click(await screen.findByRole('button', { name: 'New workflow' }));
    await user.type(screen.getByLabelText('Name'), 'x');
    await user.clear(screen.getByLabelText('Key'));
    await user.type(screen.getByLabelText('Key'), 'Bad Key');
    await user.click(screen.getByRole('button', { name: 'Create' }));

    expect((await screen.findByRole('alert')).textContent).toBe('The key field format is invalid.');
  });

  it('opens a workflow, lists its versions and opens one in the editor', async () => {
    stubApi({
      'GET /api/workflows': [200, { data: [licence], meta: { next_cursor: null } }],
      'GET /api/workflows/licence_application/versions': [200, { data: [versionSummary(2, 'draft', 'version-1'), versionSummary(1, 'published', 'v0')] }],
      'GET /api/versions/version-1': [200, { data: reviewVersion() }],
      'GET /api/versions/version-1/layout': [200, { data: emptyLayout() }],
    });
    const user = userEvent.setup();
    render(<WorkflowDesigner apiBaseUrl="/api" />);

    await user.click(await screen.findByRole('button', { name: 'Licence application' }));
    const rows = await screen.findAllByRole('row');

    expect(rows).toHaveLength(3); // the header and two versions
    expect(within(rows[2] as HTMLElement).getByRole('button', { name: 'View' })).toBeDefined();

    await user.click(within(rows[1] as HTMLElement).getByRole('button', { name: 'Edit' }));

    expect(await screen.findByText('Human task')).toBeDefined();

    await user.click(screen.getByRole('button', { name: '← Versions' }));
    expect(await screen.findAllByRole('row')).toHaveLength(3);

    await user.click(screen.getByRole('button', { name: '← Workflows' }));
    expect(await screen.findByRole('button', { name: 'Licence application' })).toBeDefined();
  });

  it('creates a draft and opens it in the editor', async () => {
    stubApi({
      'GET /api/workflows/licence_application/versions': [200, { data: [versionSummary(1, 'published', 'v0')] }],
      'POST /api/workflows/licence_application/versions': [201, { data: reviewVersion() }],
      'GET /api/versions/version-1': [200, { data: reviewVersion() }],
      'GET /api/versions/version-1/layout': [200, { data: emptyLayout() }],
    });
    const user = userEvent.setup();
    render(<WorkflowDesigner apiBaseUrl="/api" workflowKey="licence_application" />);

    await user.click(await screen.findByRole('button', { name: 'New draft' }));

    expect(await screen.findByText('Human task')).toBeDefined();
  });

  it('shows the backend message when a draft already exists', async () => {
    stubApi({
      'GET /api/workflows/licence_application/versions': [200, { data: [versionSummary(2, 'draft', 'version-1')] }],
      'POST /api/workflows/licence_application/versions': [409, { detail: 'Workflow [licence_application] already has a draft.', code: 'draft_already_exists' }],
    });
    const user = userEvent.setup();
    render(<WorkflowDesigner apiBaseUrl="/api" workflowKey="licence_application" />);

    await user.click(await screen.findByRole('button', { name: 'New draft' }));

    expect((await screen.findByRole('alert')).textContent).toBe('Workflow [licence_application] already has a draft.');
    expect(screen.getByRole('button', { name: 'New draft' }).hasAttribute('disabled')).toBe(false);
  });

  it('shows the backend message when the workflows cannot be listed', async () => {
    stubApi({ 'GET /api/workflows': [403, { detail: 'This action is unauthorized.', code: 'forbidden' }] });
    render(<WorkflowDesigner apiBaseUrl="/api" />);

    expect((await screen.findByRole('alert')).textContent).toBe('This action is unauthorized.');
  });
});
