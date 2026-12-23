import { useEffect, useMemo, useState } from 'react';
import { createApiClient } from './api/client';
import { errorMessage } from './api/errorMessage';
import { defaultActorLabel, defaultSubjectLabel, type ActorLabel, type SubjectLabel } from './subject';
import type { Task } from './types';
import { DueDate } from './DueDate';

export interface TaskInboxProps {
  /** The package API base URL, e.g. "/api/workflow/v1". */
  apiBaseUrl: string;
  /** Called when the user opens a task; the host decides where it goes. */
  onOpen: (task: Task) => void;
  /** How to show each task's business record. */
  subjectLabel?: SubjectLabel;
  /** How to show the assignee a delegated task is handled for. */
  actorLabel?: ActorLabel;
}

/** The tasks waiting for the logged-in user, oldest first. */
export function TaskInbox({ apiBaseUrl, onOpen, subjectLabel = defaultSubjectLabel, actorLabel = defaultActorLabel }: TaskInboxProps) {
  const client = useMemo(() => createApiClient(apiBaseUrl), [apiBaseUrl]);
  const [tasks, setTasks] = useState<Task[]>([]);
  const [nextCursor, setNextCursor] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  function load(after?: string): void {
    setLoading(true);
    setError(null);

    client
      .listTasks(after)
      .then((page) => {
        setTasks((current) => (after === undefined ? page.items : [...current, ...page.items]));
        setNextCursor(page.nextCursor);
      })
      .catch((caught: unknown) => setError(errorMessage(caught)))
      .finally(() => setLoading(false));
  }

  useEffect(() => {
    load();
  }, [client]);

  return (
    <section className="wfr-inbox" aria-label="My tasks">
      {error !== null && (
        <p className="wfr-error" role="alert">
          {error}
        </p>
      )}

      {tasks.length === 0 && !loading && error === null ? (
        <p className="wfr-hint">No tasks are waiting for you.</p>
      ) : (
        <table className="wfr-table">
          <thead>
            <tr>
              <th>Task</th>
              <th>Record</th>
              <th>Assigned</th>
              <th>Due</th>
            </tr>
          </thead>
          <tbody>
            {tasks.map((task) => (
              <tr key={task.id}>
                <td>
                  <button type="button" className="wfr-link" onClick={() => onOpen(task)}>
                    {task.title ?? 'Task'}
                  </button>
                  {task.on_behalf_of !== null && <span className="wfr-meta"> on behalf of {actorLabel(task.on_behalf_of)}</span>}
                </td>
                <td>{subjectLabel(task.subject_type, task.subject_id)}</td>
                <td>
                  <time dateTime={task.assigned_at}>{new Date(task.assigned_at).toLocaleString()}</time>
                </td>
                <td>
                  <DueDate dueAt={task.due_at} />
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}

      {loading && <p className="wfr-hint">Loading…</p>}

      {nextCursor !== null && !loading && (
        <button type="button" onClick={() => load(nextCursor)}>
          Load more
        </button>
      )}
    </section>
  );
}
