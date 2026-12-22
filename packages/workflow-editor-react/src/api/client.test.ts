import { afterEach, describe, expect, it, vi } from 'vitest';
import { ApiError, createApiClient } from './client';

function jsonResponse(status: number, body: unknown): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

afterEach(() => {
  vi.unstubAllGlobals();
  document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT';
});

describe('createApiClient', () => {
  it('requests a version with the session cookie and returns its data', async () => {
    const fetchMock = vi.fn().mockResolvedValue(jsonResponse(200, { data: { id: 'v1' } }));
    vi.stubGlobal('fetch', fetchMock);

    const version = await createApiClient('/api/workflow/v1/').getVersion('v1');

    expect(version).toEqual({ id: 'v1' });
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
    expect(url).toBe('/api/workflow/v1/versions/v1');
    expect(init.credentials).toBe('same-origin');
    expect(new Headers(init.headers).get('Accept')).toBe('application/json');
  });

  it('sends the XSRF-TOKEN cookie as a header', async () => {
    document.cookie = `XSRF-TOKEN=${encodeURIComponent('abc=123')}`;
    const fetchMock = vi.fn().mockResolvedValue(jsonResponse(200, { data: {} }));
    vi.stubGlobal('fetch', fetchMock);

    await createApiClient('/api').getLayout('v1');

    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
    expect(url).toBe('/api/versions/v1/layout');
    expect(new Headers(init.headers).get('X-XSRF-TOKEN')).toBe('abc=123');
  });

  it('throws the backend Problem Details as an ApiError', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(jsonResponse(404, {
      title: 'Not Found',
      status: 404,
      detail: 'Workflow version [v9] was not found.',
      code: 'workflow_version_not_found',
    })));

    const error = await createApiClient('/api').getVersion('v9').catch((caught: unknown) => caught);

    expect(error).toBeInstanceOf(ApiError);
    expect((error as ApiError).problem.code).toBe('workflow_version_not_found');
    expect((error as ApiError).message).toBe('Workflow version [v9] was not found.');
  });

  it('reports a generic problem when the error body is not Problem Details', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response('<html>Server error</html>', { status: 500 })));

    const error = (await createApiClient('/api').getVersion('v1').catch((caught: unknown) => caught)) as ApiError;

    expect(error.problem).toMatchObject({ status: 500, code: 'http_error' });
  });
});

describe('writing through the client', () => {
  it('saves a graph with its revision as JSON', async () => {
    const fetchMock = vi.fn().mockResolvedValue(jsonResponse(200, { data: { id: 'v1', revision: 3 } }));
    vi.stubGlobal('fetch', fetchMock);

    const saved = await createApiClient('/api').saveGraph('v1', 2, [], []);

    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
    expect(saved).toEqual({ id: 'v1', revision: 3 });
    expect(url).toBe('/api/versions/v1/graph');
    expect(init.method).toBe('PUT');
    expect(new Headers(init.headers).get('Content-Type')).toBe('application/json');
    expect(JSON.parse(String(init.body))).toEqual({ revision: 2, nodes: [], transitions: [] });
  });

  it('validates and publishes with POST requests', async () => {
    // A response body can be read once, so each call gets a new one.
    const fetchMock = vi.fn(async (_url: string, _init: RequestInit) => jsonResponse(200, { data: {} }));
    vi.stubGlobal('fetch', fetchMock);
    const client = createApiClient('/api');

    await client.validate('v1');
    await client.publish('v1');

    expect(fetchMock.mock.calls.map(([url, init]) => [url, (init as RequestInit).method])).toEqual([
      ['/api/versions/v1/validate', 'POST'],
      ['/api/versions/v1/publish', 'POST'],
    ]);
  });
});

describe('workflow lists', () => {
  it('returns a page of workflows with its next cursor', async () => {
    const fetchMock = vi.fn(async (_url: string, _init: RequestInit) => jsonResponse(200, { data: [{ id: 'w1' }], meta: { next_cursor: 'w1' } }));
    vi.stubGlobal('fetch', fetchMock);

    const page = await createApiClient('/api').listWorkflows('w0');

    expect(page).toEqual({ items: [{ id: 'w1' }], nextCursor: 'w1' });
    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/workflows?after=w0');
  });

  it('creates workflows and drafts by key', async () => {
    const fetchMock = vi.fn(async (_url: string, _init: RequestInit) => jsonResponse(201, { data: {} }));
    vi.stubGlobal('fetch', fetchMock);
    const client = createApiClient('/api');

    await client.createWorkflow('licence', 'Licence');
    await client.createDraft('licence');
    await client.listVersions('licence');

    expect(fetchMock.mock.calls.map(([url, init]) => [url, init?.method ?? 'GET', init?.body])).toEqual([
      ['/api/workflows', 'POST', JSON.stringify({ key: 'licence', name: 'Licence' })],
      ['/api/workflows/licence/versions', 'POST', undefined],
      ['/api/workflows/licence/versions', 'GET', undefined],
    ]);
  });
});
