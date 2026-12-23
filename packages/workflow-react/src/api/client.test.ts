import { afterEach, describe, expect, it, vi } from 'vitest';
import { instance, json, task } from '../test/fixtures';
import { ApiError, createApiClient, startWorkflow } from './client';

function stubFetch(response: () => Response) {
  const fetchMock = vi.fn(async (_url: string, _init: RequestInit) => response());
  vi.stubGlobal('fetch', fetchMock);

  return fetchMock;
}

afterEach(() => {
  vi.unstubAllGlobals();
  document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT';
});

describe('createApiClient', () => {
  it('lists tasks a page at a time', async () => {
    const fetchMock = stubFetch(() => json({ data: [task()], meta: { next_cursor: 'assignment-1' } }));

    const page = await createApiClient('/api/').listTasks('assignment 0');

    expect(page).toEqual({ items: [task()], nextCursor: 'assignment-1' });
    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/tasks?after=assignment%200');
  });

  it('starts a workflow for a record and sends the XSRF token', async () => {
    document.cookie = 'XSRF-TOKEN=abc%3D';
    const fetchMock = stubFetch(() => json({ data: instance() }, 201));

    const started = await startWorkflow('/api', 'licence_application', { subjectType: 'application', subjectId: '1001', context: { cost: 5 } });

    const [url, init] = fetchMock.mock.calls[0] ?? [];
    const headers = new Headers(init?.headers);
    expect(started.id).toBe('instance-1');
    expect(url).toBe('/api/workflows/licence_application/instances');
    expect(init?.method).toBe('POST');
    expect(JSON.parse(String(init?.body))).toEqual({ subject_type: 'application', subject_id: '1001', context: { cost: 5 } });
    expect(headers.get('X-XSRF-TOKEN')).toBe('abc=');
    expect(init?.credentials).toBe('same-origin');
  });

  it('turns Problem Details into an ApiError', async () => {
    stubFetch(() => json({ detail: 'No published version.', code: 'no_published_version' }, 409));

    const error = await createApiClient('/api').startWorkflow('x', { subjectType: 'a', subjectId: '1' }).catch((caught: unknown) => caught);

    expect(error).toBeInstanceOf(ApiError);
    expect((error as ApiError).problem).toMatchObject({ status: 409, code: 'no_published_version', detail: 'No published version.' });
  });

  it('reports a response that is not Problem Details with a generic message', async () => {
    stubFetch(() => new Response('<html>', { status: 500 }));

    const error = await createApiClient('/api').listTasks().catch((caught: unknown) => caught);

    expect((error as ApiError).problem).toMatchObject({ status: 500, code: 'http_error' });
  });
});

describe('instance calls', () => {
  it('posts each action to its route', async () => {
    const fetchMock = stubFetch(() => json({ data: instance() }));
    const client = createApiClient('/api');

    await client.complete('i 1', 'review', 'approved');
    await client.returnTask('i 1', 'review', 'Why?');
    await client.resubmit('i 1');
    await client.cancel('i 1', 'Withdrawn.');

    expect(fetchMock.mock.calls.map(([url, init]) => [url, init.method, init.body])).toEqual([
      ['/api/instances/i%201/complete', 'POST', '{"node_id":"review","outcome":"approved"}'],
      ['/api/instances/i%201/return', 'POST', '{"node_id":"review","reason":"Why?"}'],
      ['/api/instances/i%201/resubmit', 'POST', undefined],
      ['/api/instances/i%201/cancel', 'POST', '{"reason":"Withdrawn."}'],
    ]);
  });
});
