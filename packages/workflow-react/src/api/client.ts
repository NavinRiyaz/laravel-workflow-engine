import type { Page, Problem, Task, WorkflowInstance } from '../types';

/** An API error, carrying the backend's Problem Details. */
export class ApiError extends Error {
  readonly problem: Problem;

  constructor(problem: Problem) {
    super(problem.detail);
    this.name = 'ApiError';
    this.problem = problem;
  }
}

/** The business record a workflow runs for, and its starting data. */
export interface StartInput {
  subjectType: string;
  subjectId: string;
  context?: Record<string, unknown>;
}

export interface ApiClient {
  listTasks(after?: string): Promise<Page<Task>>;
  startWorkflow(workflowKey: string, input: StartInput): Promise<WorkflowInstance>;
}

/**
 * A small client for the package REST API. It uses the host app's session
 * cookie, and sends Laravel's XSRF-TOKEN cookie back as a header.
 */
export function createApiClient(baseUrl: string): ApiClient {
  const base = baseUrl.replace(/\/+$/, '');

  async function request<T>(path: string, init: RequestInit = {}): Promise<T> {
    const body = await send<{ data: T }>(path, init);

    return body.data;
  }

  async function send<T>(path: string, init: RequestInit = {}): Promise<T> {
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

    return (await response.json()) as T;
  }

  return {
    listTasks: async (after) => {
      const query = after === undefined ? '' : `?after=${encodeURIComponent(after)}`;
      const body = await send<{ data: Task[]; meta: { next_cursor: string | null } }>(`/tasks${query}`);

      return { items: body.data, nextCursor: body.meta.next_cursor };
    },
    startWorkflow: (workflowKey, input) =>
      request<WorkflowInstance>(`/workflows/${encodeURIComponent(workflowKey)}/instances`, {
        method: 'POST',
        body: JSON.stringify({
          subject_type: input.subjectType,
          subject_id: input.subjectId,
          ...(input.context === undefined ? {} : { context: input.context }),
        }),
      }),
  };
}

/** Start a workflow for a business record, e.g. from the record's own page. */
export function startWorkflow(apiBaseUrl: string, workflowKey: string, input: StartInput): Promise<WorkflowInstance> {
  return createApiClient(apiBaseUrl).startWorkflow(workflowKey, input);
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
