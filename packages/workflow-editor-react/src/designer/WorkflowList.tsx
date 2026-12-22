import { useEffect, useState, type FormEvent } from 'react';
import type { ApiClient } from '../api/client';
import { errorMessage } from '../api/errorMessage';
import type { WorkflowSummary } from '../types';
import { suggestKey } from './suggestKey';

interface WorkflowListProps {
  client: ApiClient;
  onOpen: (workflowKey: string) => void;
}

/** All workflows, oldest first, with a form to create one. */
export function WorkflowList({ client, onOpen }: WorkflowListProps) {
  const [workflows, setWorkflows] = useState<WorkflowSummary[]>([]);
  const [nextCursor, setNextCursor] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [creating, setCreating] = useState(false);

  function load(after?: string): void {
    setLoading(true);
    setError(null);

    client
      .listWorkflows(after)
      .then((page) => {
        setWorkflows((current) => (after === undefined ? page.items : [...current, ...page.items]));
        setNextCursor(page.nextCursor);
      })
      .catch((caught: unknown) => setError(errorMessage(caught)))
      .finally(() => setLoading(false));
  }

  // Load the first page once; the client never changes while mounted.
  useEffect(() => {
    load();
  }, [client]);

  return (
    <section className="wfe-screen" aria-label="Workflows">
      <header className="wfe-screen-header">
        <h2>Workflows</h2>
        {!creating && (
          <button type="button" onClick={() => setCreating(true)}>
            New workflow
          </button>
        )}
      </header>

      {creating && (
        <NewWorkflowForm
          client={client}
          onCreated={(workflow) => onOpen(workflow.key)}
          onCancel={() => setCreating(false)}
        />
      )}

      {error !== null && (
        <p className="wfe-error" role="alert">
          {error}
        </p>
      )}

      {workflows.length === 0 && !loading && error === null ? (
        <p className="wfe-hint">No workflows yet. Create the first one.</p>
      ) : (
        <table className="wfe-table">
          <thead>
            <tr>
              <th>Name</th>
              <th>Key</th>
              <th>Status</th>
            </tr>
          </thead>
          <tbody>
            {workflows.map((workflow) => (
              <tr key={workflow.id}>
                <td>
                  <button type="button" className="wfe-link" onClick={() => onOpen(workflow.key)}>
                    {workflow.name}
                  </button>
                </td>
                <td>
                  <code>{workflow.key}</code>
                </td>
                <td>{workflow.status}</td>
              </tr>
            ))}
          </tbody>
        </table>
      )}

      {loading && <p className="wfe-hint">Loading…</p>}
      {!loading && nextCursor !== null && (
        <button type="button" onClick={() => load(nextCursor)}>
          Load more
        </button>
      )}
    </section>
  );
}

interface NewWorkflowFormProps {
  client: ApiClient;
  onCreated: (workflow: WorkflowSummary) => void;
  onCancel: () => void;
}

function NewWorkflowForm({ client, onCreated, onCancel }: NewWorkflowFormProps) {
  const [name, setName] = useState('');
  const [key, setKey] = useState('');
  // Stop suggesting once the user has typed their own key.
  const [keyEdited, setKeyEdited] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);

  function submit(event: FormEvent): void {
    event.preventDefault();
    setBusy(true);
    setError(null);

    client
      .createWorkflow(key, name)
      .then(onCreated)
      .catch((caught: unknown) => {
        setError(errorMessage(caught));
        setBusy(false);
      });
  }

  return (
    <form className="wfe-form" onSubmit={submit} aria-label="New workflow">
      <label>
        Name
        <input
          value={name}
          required
          onChange={(event) => {
            setName(event.target.value);
            if (!keyEdited) {
              setKey(suggestKey(event.target.value));
            }
          }}
        />
      </label>
      <label>
        Key
        <input
          value={key}
          required
          onChange={(event) => {
            setKey(event.target.value);
            setKeyEdited(true);
          }}
        />
      </label>
      {error !== null && (
        <p className="wfe-error" role="alert">
          {error}
        </p>
      )}
      <div className="wfe-form-actions">
        <button type="submit" disabled={busy}>
          Create
        </button>
        <button type="button" onClick={onCancel}>
          Cancel
        </button>
      </div>
    </form>
  );
}
