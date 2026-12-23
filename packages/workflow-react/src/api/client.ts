import type { HistoryEntry, Page, Problem, Task, Instance } from '../types';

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
  startWorkflow(workflowKey: string, input: StartInput): Promise<Instance>;
  getInstance(instanceId: string): Promise<Instance>;
  getHistory(instanceId: string): Promise<HistoryEntry[]>;
  // Task actions name the task by its node ID, since parallel branches can
  // wait at several tasks at once (ADR-084).
  complete(instanceId: string, nodeId: string, outcome: string): Promise<Instance>;
  returnTask(instanceId: string, nodeId: string, reason: string): Promise<Instance>;
  resubmit(instanceId: string): Promise<Instance>;
  cancel(instanceId: string, reason: string): Promise<Instance>;
  delegate(instanceId: string, nodeId: string, to: string, reason: string): Promise<Instance>;
  takeBack(instanceId: string, nodeId: string): Promise<Instance>;
  reassign(instanceId: string, nodeId: string, from: string, to: string, reason: string): Promise<Instance>;
  addAssignee(instanceId: string, nodeId: string, assignee: string, reason: string): Promise<Instance>;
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

  const instance = (instanceId: string, path = ''): string => `/instances/${encodeURIComponent(instanceId)}${path}`;

  const post = (path: string, body?: Record<string, string>): Promise<Instance> =>
    request<Instance>(path, { method: 'POST', ...(body === undefined ? {} : { body: JSON.stringify(body) }) });

  return {
    listTasks: async (after) => {
      const query = after === undefined ? '' : `?after=${encodeURIComponent(after)}`;
      const body = await send<{ data: Task[]; meta: { next_cursor: string | null } }>(`/tasks${query}`);

      return { items: body.data, nextCursor: body.meta.next_cursor };
    },
    startWorkflow: (workflowKey, input) =>
      request<Instance>(`/workflows/${encodeURIComponent(workflowKey)}/instances`, {
        method: 'POST',
        body: JSON.stringify({
          subject_type: input.subjectType,
          subject_id: input.subjectId,
          ...(input.context === undefined ? {} : { context: input.context }),
        }),
      }),
    getInstance: (instanceId) => request<Instance>(instance(instanceId)),
    getHistory: (instanceId) => request<HistoryEntry[]>(instance(instanceId, '/history')),
    complete: (instanceId, nodeId, outcome) => post(instance(instanceId, '/complete'), { node_id: nodeId, outcome }),
    returnTask: (instanceId, nodeId, reason) => post(instance(instanceId, '/return'), { node_id: nodeId, reason }),
    resubmit: (instanceId) => post(instance(instanceId, '/resubmit')),
    cancel: (instanceId, reason) => post(instance(instanceId, '/cancel'), { reason }),
    delegate: (instanceId, nodeId, to, reason) => post(instance(instanceId, '/delegate'), { node_id: nodeId, to, reason }),
    takeBack: (instanceId, nodeId) => post(instance(instanceId, '/take-back'), { node_id: nodeId }),
    reassign: (instanceId, nodeId, from, to, reason) =>
      post(instance(instanceId, '/reassign'), { node_id: nodeId, from, to, reason }),
    addAssignee: (instanceId, nodeId, assignee, reason) =>
      post(instance(instanceId, '/assignees'), { node_id: nodeId, assignee, reason }),
  };
}

/** Start a workflow for a business record, e.g. from the record's own page. */
export function startWorkflow(apiBaseUrl: string, workflowKey: string, input: StartInput): Promise<Instance> {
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
