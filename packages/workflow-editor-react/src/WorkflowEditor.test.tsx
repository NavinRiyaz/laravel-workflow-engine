import { render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { emptyLayout, reviewVersion } from './test/fixtures';
import { WorkflowEditor } from './WorkflowEditor';

function stubApi(responses: Record<string, [number, unknown]>): void {
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    const [status, body] = responses[url] ?? [404, { detail: 'Not found.', code: 'not_found' }];

    return new Response(JSON.stringify(body), { status });
  }));
}

afterEach(() => {
  vi.unstubAllGlobals();
});

describe('WorkflowEditor', () => {
  it('loads a version and shows its nodes on the canvas', async () => {
    stubApi({
      '/api/versions/version-1': [200, { data: reviewVersion() }],
      '/api/versions/version-1/layout': [200, { data: emptyLayout() }],
    });

    render(<WorkflowEditor apiBaseUrl="/api" versionId="version-1" />);

    expect(screen.getByText('Loading workflow…')).toBeDefined();
    expect(await screen.findByText('Human task')).toBeDefined();
    expect(screen.getByText('Action: documents.notify')).toBeDefined();
    expect(screen.getByText('Version 3')).toBeDefined();
    expect(screen.getByText('draft')).toBeDefined();
  });

  it('shows the backend message when the version cannot be loaded', async () => {
    stubApi({
      '/api/versions/missing': [404, { detail: 'Workflow version [missing] was not found.', code: 'workflow_version_not_found' }],
      '/api/versions/missing/layout': [404, { detail: 'Workflow version [missing] was not found.', code: 'workflow_version_not_found' }],
    });

    render(<WorkflowEditor apiBaseUrl="/api" versionId="missing" />);

    expect((await screen.findByRole('alert')).textContent).toBe('Workflow version [missing] was not found.');
  });

  it('shows a general message when the network fails', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValue(new TypeError('Failed to fetch')));

    render(<WorkflowEditor apiBaseUrl="/api" versionId="version-1" />);

    expect((await screen.findByRole('alert')).textContent).toContain('Check your connection');
  });
});
