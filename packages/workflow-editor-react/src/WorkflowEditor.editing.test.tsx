import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { emptyLayout, reviewVersion } from './test/fixtures';
import type { RoleOption, WorkflowVersion } from './types';
import { WorkflowEditor } from './WorkflowEditor';

interface Call {
  method: string;
  url: string;
  body: unknown;
}

let calls: Call[];
/** What GET /roles returns; null means the host keeps no roles table. */
let roles: RoleOption[] | null = null;

/** A fake API: GETs return the fixtures; writes return the given responses. */
function stubApi(version: WorkflowVersion, writes: Record<string, [number, unknown]> = {}): void {
  calls = [];

  vi.stubGlobal('fetch', vi.fn(async (url: string, init: RequestInit = {}) => {
    const method = init.method ?? 'GET';
    calls.push({ method, url, body: init.body === undefined ? undefined : JSON.parse(String(init.body)) });

    if (method === 'GET' && url.endsWith('/roles')) {
      return new Response(JSON.stringify({ data: roles ?? [], meta: { configured: roles !== null } }), { status: 200 });
    }

    if (method === 'GET') {
      const body = url.endsWith('/layout') ? emptyLayout() : version;

      return new Response(JSON.stringify({ data: body }), { status: 200 });
    }

    const [status, body] = writes[`${method} ${url}`] ?? [200, { data: version }];

    return new Response(JSON.stringify(body), { status });
  }));
}

async function openEditor(version = reviewVersion()) {
  const user = userEvent.setup();
  render(<WorkflowEditor apiBaseUrl="/api" versionId={version.id} />);
  await screen.findByText('Human task');

  return user;
}

const button = (name: string) => screen.getByRole('button', { name });

beforeEach(() => {
  roles = null;
  vi.stubGlobal('confirm', vi.fn(() => true));
});

afterEach(() => {
  vi.unstubAllGlobals();
});

describe('editing a draft', () => {
  it('adds a node and marks the draft as changed', async () => {
    stubApi(reviewVersion());
    const user = await openEditor();

    expect(button('Save').hasAttribute('disabled')).toBe(true);

    await user.click(button('+ Action'));

    expect(screen.getAllByText('Action')).toHaveLength(2); // the node and the panel heading
    expect(screen.getByText('Unsaved changes')).toBeDefined();
    expect(button('Save').hasAttribute('disabled')).toBe(false);
    // The backend checks the saved draft, so these wait for a save.
    expect(button('Validate').hasAttribute('disabled')).toBe(true);
    expect(button('Publish').hasAttribute('disabled')).toBe(true);
  });

  it('edits a node in the properties panel and saves the graph, then the layout', async () => {
    const version = reviewVersion();
    stubApi(version, { 'PUT /api/versions/version-1/graph': [200, { data: { ...version, revision: 3 } }] });
    const user = await openEditor(version);

    await user.click(button('+ Action'));
    const panel = screen.getByRole('complementary', { name: 'Properties' });
    await user.type(within(panel).getByLabelText('Action ID'), 'documents.archive');
    await user.click(button('Save'));

    expect(await screen.findByRole('status')).toHaveProperty('textContent', 'Saved.');
    const writes = calls.filter((call) => call.method === 'PUT');
    expect(writes.map((call) => call.url)).toEqual(['/api/versions/version-1/graph', '/api/versions/version-1/layout']);

    const graph = writes[0]?.body as { revision: number; nodes: Array<{ id: string; type: string; configuration: unknown }> };
    expect(graph.revision).toBe(2);
    expect(graph.nodes).toHaveLength(5);
    expect(graph.nodes[4]).toMatchObject({ type: 'core.action', configuration: { action: 'documents.archive' } });
    expect(graph.nodes[4]?.id).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);

    const layout = writes[1]?.body as { nodes: Record<string, unknown> };
    expect(Object.keys(layout.nodes)).toContain(graph.nodes[4]?.id);
    expect(screen.queryByText('Unsaved changes')).toBeNull();
  });

  it('sends the next save with the revision the backend returned', async () => {
    const version = reviewVersion();
    stubApi(version, { 'PUT /api/versions/version-1/graph': [200, { data: { ...version, revision: 7 } }] });
    const user = await openEditor(version);

    await user.click(button('+ End'));
    await user.click(button('Save'));
    await screen.findByText('Saved.');
    await user.click(button('+ End'));
    await user.click(button('Save'));

    await waitFor(() => expect(calls.filter((call) => call.url.endsWith('/graph'))).toHaveLength(2));
    const graphSaves = calls.filter((call) => call.url.endsWith('/graph'));
    expect((graphSaves[1]?.body as { revision: number }).revision).toBe(7);
  });

  it('assigns a role chosen by name and saves its id', async () => {
    roles = [
      { id: '5', label: 'DLC Officer' },
      { id: '3', label: 'SDLC Officer' },
    ];
    stubApi(reviewVersion());
    const user = await openEditor();

    await user.click(button('+ Human task'));
    await user.click(button('Add assignee'));
    await user.selectOptions(screen.getByLabelText('Assignee 1 role'), 'SDLC Officer');
    await user.click(button('Add assignee'));
    await user.selectOptions(screen.getByLabelText('Assignee 2 type'), 'user');
    await user.type(screen.getByLabelText('Assignee 2 user ID'), '42');
    await user.click(button('Save'));
    await screen.findByText('Saved.');

    const saved = (calls.find((call) => call.url.endsWith('/graph'))?.body as { nodes: Array<{ configuration: Record<string, unknown> }> }).nodes;
    expect(saved[saved.length - 1]?.configuration['assignees']).toEqual([
      { type: 'role', id: '3' },
      { type: 'user', id: '42' },
    ]);

    await user.click(button('Remove assignee 1'));
    expect(screen.getByLabelText<HTMLInputElement>('Assignee 1 user ID').value).toBe('42');
  });

  it('types a role id when the host keeps no roles table', async () => {
    stubApi(reviewVersion());
    const user = await openEditor();

    await user.click(button('+ Human task'));
    await user.click(button('Add assignee'));
    await user.selectOptions(screen.getByLabelText('Assignee 1 type'), 'role');

    expect(screen.getByLabelText('Assignee 1 role ID')).toBeDefined();
    expect(screen.queryByLabelText('Assignee 1 role')).toBeNull();
  });

  it('writes human task outcomes as a list', async () => {
    stubApi(reviewVersion());
    const user = await openEditor();

    await user.click(button('+ Human task'));
    await user.type(screen.getByLabelText('Outcomes (comma-separated)'), 'approved, rejected,');
    await user.click(button('Save'));

    await screen.findByText('Saved.');
    const graph = calls.find((call) => call.url.endsWith('/graph'))?.body as { nodes: Array<{ configuration: unknown }> };
    expect(graph.nodes[4]?.configuration).toEqual({ outcomes: ['approved', 'rejected'] });
  });

  it('names a human task and shows the name on the canvas', async () => {
    stubApi(reviewVersion());
    const user = await openEditor();

    await user.click(button('+ Human task'));
    await user.type(screen.getByLabelText('Title'), 'Clerk review');
    await user.click(button('Save'));

    await screen.findByText('Saved.');
    expect(screen.getByText('Human task: Clerk review')).toBeDefined();
    const graph = calls.find((call) => call.url.endsWith('/graph'))?.body as { nodes: Array<{ configuration: unknown }> };
    expect(graph.nodes[4]?.configuration).toEqual({ title: 'Clerk review' });
  });

  it('excludes the starter and the deciders of another task, and removes the rules when cleared', async () => {
    stubApi(reviewVersion());
    const user = await openEditor();

    await user.click(button('+ Human task'));
    await user.click(screen.getByLabelText('The person who started the workflow'));
    await user.click(screen.getByLabelText('Whoever decided: Untitled human task'));
    await user.click(button('Save'));

    await screen.findByText('Saved.');
    let graph = calls.filter((call) => call.url.endsWith('/graph')).at(-1)?.body as { nodes: Array<{ configuration: unknown }> };
    expect(graph.nodes[4]?.configuration).toEqual({ separation_of_duties: { exclude_starter: true, exclude_deciders_of: ['review'] } });

    await user.click(screen.getByLabelText('The person who started the workflow'));
    await user.click(screen.getByLabelText('Whoever decided: Untitled human task'));
    await user.click(button('Save'));

    await waitFor(() => expect(calls.filter((call) => call.url.endsWith('/graph'))).toHaveLength(2));
    graph = calls.filter((call) => call.url.endsWith('/graph')).at(-1)?.body as { nodes: Array<{ configuration: unknown }> };
    expect(graph.nodes[4]?.configuration).toEqual({});
  });

  it('configures a task that several assignees must approve', async () => {
    stubApi(reviewVersion());
    const user = await openEditor();

    await user.click(button('+ Human task'));
    await user.type(screen.getByLabelText('Outcomes (comma-separated)'), 'approved, rejected,');
    await user.selectOptions(screen.getByLabelText('After resubmission, assign to'), 'specific_assignee');
    await user.selectOptions(screen.getByLabelText('Who must approve'), 'threshold');
    await user.type(screen.getByLabelText('Approvals needed'), '3');

    expect(screen.queryByLabelText('After resubmission, assign to')).toBeNull();
    expect(screen.getByText('After resubmission, every assignee votes again.')).toBeDefined();

    await user.click(button('Save'));
    await screen.findByText('Saved.');
    const graph = calls.find((call) => call.url.endsWith('/graph'))?.body as { nodes: Array<{ configuration: unknown }> };
    expect(graph.nodes[4]?.configuration).toEqual({
      outcomes: ['approved', 'rejected'],
      approval: { strategy: 'threshold', outcome: 'approved', count: 3 },
    });
  });

  it('adds a parallel split and a join that waits for a number of branches', async () => {
    stubApi(reviewVersion());
    const user = await openEditor();

    await user.click(button('+ Parallel split'));
    expect(screen.getByText('Starts every connected branch at once. All branches must meet at one join.')).toBeDefined();

    await user.click(button('+ Join'));
    await user.selectOptions(screen.getByLabelText('Continue after'), 'threshold');
    await user.clear(screen.getByLabelText('Number of branches'));
    await user.type(screen.getByLabelText('Number of branches'), '3');

    expect(screen.getByText('Join: 3 branches')).toBeDefined();

    await user.click(button('Save'));
    await screen.findByText('Saved.');
    const graph = calls.find((call) => call.url.endsWith('/graph'))?.body as { nodes: Array<{ type: string; configuration: unknown }> };
    expect(graph.nodes.slice(-2)).toEqual([
      expect.objectContaining({ type: 'core.parallel', configuration: {} }),
      expect.objectContaining({ type: 'core.join', configuration: { policy: 'threshold', count: 3 } }),
    ]);
  });

  it('sets when a human task is due and when to remind, and removes the deadline when cleared', async () => {
    stubApi(reviewVersion());
    const user = await openEditor();

    await user.click(button('+ Human task'));
    await user.type(screen.getByLabelText('Due after (e.g. P3D or PT4H)'), 'P3D');
    await user.type(screen.getByLabelText('Remind after (e.g. P2D)'), 'P2D');
    await user.click(button('Save'));
    await screen.findByText('Saved.');

    const saved = (calls.find((call) => call.url.endsWith('/graph'))?.body as { nodes: Array<{ configuration: Record<string, unknown> }> }).nodes;
    expect(saved[saved.length - 1]?.configuration['deadline']).toEqual({ due: 'P3D', remind: 'P2D' });

    await user.clear(screen.getByLabelText('Due after (e.g. P3D or PT4H)'));
    await user.clear(screen.getByLabelText('Remind after (e.g. P2D)'));
    await user.click(button('Save'));

    await waitFor(() => expect(calls.filter((call) => call.url.endsWith('/graph'))).toHaveLength(2));
    const cleared = (calls.filter((call) => call.url.endsWith('/graph'))[1]?.body as { nodes: Array<{ configuration: Record<string, unknown> }> }).nodes;
    expect(cleared[cleared.length - 1]?.configuration).not.toHaveProperty('deadline');
  });

  it('adds a decision that explains how its connections choose a path', async () => {
    stubApi(reviewVersion());
    const user = await openEditor();

    await user.click(button('+ Decision'));

    expect(screen.getByRole('heading', { name: 'Decision' })).toBeDefined();
    expect(screen.getByText(/exactly one\s+connection the fallback/)).toBeDefined();
  });

  it('deletes the selected node', async () => {
    stubApi(reviewVersion());
    const user = await openEditor();

    await user.click(button('+ Action'));
    await user.click(button('Delete'));

    await waitFor(() => expect(screen.queryAllByText('Action')).toHaveLength(0));
    expect(screen.getByText('Select a node or connection to see its properties.')).toBeDefined();
  });

  it('shows the backend message when a save is rejected', async () => {
    stubApi(reviewVersion(), {
      'PUT /api/versions/version-1/graph': [422, { detail: 'A human task must list its outcomes.', code: 'invalid_workflow_graph' }],
    });
    const user = await openEditor();

    await user.click(button('+ Human task'));
    await user.click(button('Save'));

    expect((await screen.findByRole('alert')).textContent).toBe('A human task must list its outcomes.');
    expect(screen.getByText('Unsaved changes')).toBeDefined();
    expect(calls.some((call) => call.url.endsWith('/layout') && call.method === 'PUT')).toBe(false);
  });

  it('offers a reload after someone else saved first', async () => {
    stubApi(reviewVersion(), {
      'PUT /api/versions/version-1/graph': [409, { detail: 'The draft was changed by someone else.', code: 'workflow_version_conflict' }],
    });
    const user = await openEditor();

    await user.click(button('+ End'));
    await user.click(button('Save'));
    await user.click(await screen.findByRole('button', { name: 'Reload' }));

    expect(window.confirm).toHaveBeenCalledWith('Reload the saved version? Your unsaved changes will be lost.');
    // Version, layout and roles, loaded once and again after the reload.
    await waitFor(() => expect(calls.filter((call) => call.method === 'GET')).toHaveLength(6));
    expect(await screen.findByText('Human task')).toBeDefined();
    expect(screen.queryByText('Unsaved changes')).toBeNull();
  });

  it('validates and publishes a saved draft, which then becomes read-only', async () => {
    const version = reviewVersion();
    stubApi(version, {
      'POST /api/versions/version-1/validate': [200, { data: { valid: true } }],
      'POST /api/versions/version-1/publish': [200, { data: { ...version, status: 'published' } }],
    });
    const user = await openEditor(version);

    await user.click(button('Validate'));
    expect(await screen.findByText('The draft is valid and can be published.')).toBeDefined();

    await user.click(button('Publish'));

    expect(await screen.findByText('Version 3 is published.')).toBeDefined();
    expect(screen.getByText('published')).toBeDefined();
    expect(screen.queryByRole('button', { name: 'Save' })).toBeNull();
    expect(screen.queryByRole('button', { name: '+ Action' })).toBeNull();
  });

  it('does not publish when the confirmation is declined', async () => {
    stubApi(reviewVersion());
    vi.stubGlobal('confirm', vi.fn(() => false));
    const user = await openEditor();

    await user.click(button('Publish'));

    expect(calls.some((call) => call.url.endsWith('/publish'))).toBe(false);
  });
});

describe('a new workflow', () => {
  it('offers a start node only while the draft has none', async () => {
    const empty = { ...reviewVersion(), nodes: [], transitions: [] };
    stubApi(empty);
    const user = userEvent.setup();
    render(<WorkflowEditor apiBaseUrl="/api" versionId={empty.id} />);

    await user.click(await screen.findByRole('button', { name: '+ Start' }));

    expect(screen.getAllByText('Start')).toHaveLength(2); // the node and the panel heading
    expect(screen.queryByRole('button', { name: '+ Start' })).toBeNull();
  });
});

describe('a published version', () => {
  it('is shown without editing controls', async () => {
    stubApi({ ...reviewVersion(), status: 'published' });
    await openEditor({ ...reviewVersion(), status: 'published' });

    expect(screen.queryByRole('group', { name: 'Add a node' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Save' })).toBeNull();
  });
});
