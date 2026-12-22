import type { Problem, WorkflowLayout, WorkflowNode, WorkflowTransition, WorkflowVersion } from '../types';

/** An API error, carrying the backend's Problem Details. */
export class ApiError extends Error {
  readonly problem: Problem;

  constructor(problem: Problem) {
    super(problem.detail);
    this.name = 'ApiError';
    this.problem = problem;
  }
}

export interface ApiClient {
  getVersion(versionId: string): Promise<WorkflowVersion>;
  getLayout(versionId: string): Promise<WorkflowLayout>;
  saveGraph(versionId: string, revision: number, nodes: WorkflowNode[], transitions: WorkflowTransition[]): Promise<WorkflowVersion>;
  saveLayout(versionId: string, layout: WorkflowLayout): Promise<WorkflowLayout>;
  validate(versionId: string): Promise<{ valid: true }>;
  publish(versionId: string): Promise<WorkflowVersion>;
}

/**
 * A small client for the package REST API. It uses the host app's session
 * cookie, and sends Laravel's XSRF-TOKEN cookie back as a header.
 */
export function createApiClient(baseUrl: string): ApiClient {
  const base = baseUrl.replace(/\/+$/, '');

  async function request<T>(path: string, init: RequestInit = {}): Promise<T> {
    const headers = new Headers(init.headers);
    headers.set('Accept', 'application/json');

    const xsrfToken = readCookie('XSRF-TOKEN');
    if (xsrfToken !== null) {
      headers.set('X-XSRF-TOKEN', xsrfToken);
    }

    if (init.body !== undefined) {
      headers.set('Content-Type', 'application/json');
    }

    const response = await fetch(`${base}${path}`, { ...init, headers, credentials: 'same-origin' });

    if (!response.ok) {
      throw new ApiError(await readProblem(response));
    }

    const body = (await response.json()) as { data: T };

    return body.data;
  }

  const version = (versionId: string, path = ''): string => `/versions/${encodeURIComponent(versionId)}${path}`;

  return {
    getVersion: (versionId) => request<WorkflowVersion>(version(versionId)),
    getLayout: (versionId) => request<WorkflowLayout>(version(versionId, '/layout')),
    saveGraph: (versionId, revision, nodes, transitions) =>
      request<WorkflowVersion>(version(versionId, '/graph'), {
        method: 'PUT',
        body: JSON.stringify({ revision, nodes, transitions }),
      }),
    saveLayout: (versionId, layout) =>
      request<WorkflowLayout>(version(versionId, '/layout'), { method: 'PUT', body: JSON.stringify(layout) }),
    validate: (versionId) => request<{ valid: true }>(version(versionId, '/validate'), { method: 'POST' }),
    publish: (versionId) => request<WorkflowVersion>(version(versionId, '/publish'), { method: 'POST' }),
  };
}

async function readProblem(response: Response): Promise<Problem> {
  try {
    const body = (await response.json()) as Partial<Problem>;

    if (typeof body.detail === 'string' && typeof body.code === 'string') {
      return { title: response.statusText, ...body, status: response.status } as Problem;
    }
  } catch {
    // Not JSON: fall through to a generic problem.
  }

  return {
    title: response.statusText,
    status: response.status,
    detail: `The request failed with status ${response.status}.`,
    code: 'http_error',
  };
}

function readCookie(name: string): string | null {
  const prefix = `${name}=`;
  const cookie = document.cookie.split('; ').find((part) => part.startsWith(prefix));

  return cookie === undefined ? null : decodeURIComponent(cookie.slice(prefix.length));
}
