import { useEffect, useMemo, useState, type FormEvent } from 'react';
import { createApiClient } from './api/client';
import { errorMessage } from './api/errorMessage';
import { describe, humanize } from './history';
import { defaultActorLabel, defaultSubjectLabel, type ActorLabel, type SubjectLabel } from './subject';
import type { HistoryEntry, Instance } from './types';

export interface WorkflowInstanceProps {
  /** The package API base URL, e.g. "/api/workflow/v1". */
  apiBaseUrl: string;
  /** The public ID of the workflow instance. */
  instanceId: string;
  /** How to show the business record. */
  subjectLabel?: SubjectLabel;
  /** How to show an actor ID from the history, e.g. a user's name. */
  actorLabel?: ActorLabel;
  /** Show a Cancel button; the backend still checks the workflow.cancel Gate. */
  allowCancel?: boolean;
}

const FINISHED = ['completed', 'failed', 'cancelled'];

/** One workflow: its status, the waiting task with its actions, and its history. */
export function WorkflowInstance({
  apiBaseUrl,
  instanceId,
  subjectLabel = defaultSubjectLabel,
  actorLabel = defaultActorLabel,
  allowCancel = false,
}: WorkflowInstanceProps) {
  const client = useMemo(() => createApiClient(apiBaseUrl), [apiBaseUrl]);
  const [instance, setInstance] = useState<Instance | null>(null);
  const [history, setHistory] = useState<HistoryEntry[]>([]);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [actionError, setActionError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [reasonFor, setReasonFor] = useState<'return' | 'cancel' | null>(null);

  useEffect(() => {
    setInstance(null);
    setLoadError(null);

    Promise.all([client.getInstance(instanceId), client.getHistory(instanceId)])
      .then(([loaded, entries]) => {
        setInstance(loaded);
        setHistory(entries);
      })
      .catch((caught: unknown) => setLoadError(errorMessage(caught)));
  }, [client, instanceId]);

  async function act(action: () => Promise<Instance>): Promise<void> {
    setBusy(true);
    setActionError(null);

    try {
      setInstance(await action());
      setReasonFor(null);
      setHistory(await client.getHistory(instanceId));
    } catch (caught) {
      setActionError(errorMessage(caught));
    } finally {
      setBusy(false);
    }
  }

  function decide(outcome: string): void {
    if (window.confirm(`Record the outcome "${humanize(outcome)}"?`)) {
      void act(() => client.complete(instanceId, outcome));
    }
  }

  if (loadError !== null) {
    return (
      <p className="wfr-error" role="alert">
        {loadError}
      </p>
    );
  }

  if (instance === null) {
    return <p className="wfr-hint">Loading…</p>;
  }

  const task = instance.status === 'waiting' ? instance.waiting_task : null;
  const finished = FINISHED.includes(instance.status);

  return (
    <section className="wfr-instance" aria-label="Workflow">
      <header className="wfr-instance-header">
        <h2>{subjectLabel(instance.subject_type, instance.subject_id)}</h2>
        <span className="wfr-meta">
          {instance.workflow_key} · version {instance.version_number}
        </span>
        <span className={`wfr-status wfr-status-${instance.status}`}>{instance.status}</span>
      </header>

      {task !== null && (
        <div className="wfr-task">
          <h3>{task.title ?? 'Task'}</h3>
          {task.approvals !== null && (
            <p className="wfr-meta">
              {task.approvals.received} of {task.approvals.required} approvals
            </p>
          )}
          {task.assigned_to_me ? (
            <div className="wfr-actions">
              {task.outcomes.map((outcome) => (
                <button key={outcome} type="button" disabled={busy} onClick={() => decide(outcome)}>
                  {humanize(outcome)}
                </button>
              ))}
              <button type="button" disabled={busy} onClick={() => setReasonFor('return')}>
                Return for clarification
              </button>
            </div>
          ) : (
            <p className="wfr-hint">This task is waiting for someone else.</p>
          )}
        </div>
      )}

      {instance.status === 'returned' && (
        <div className="wfr-task">
          <h3>Returned for clarification</h3>
          <div className="wfr-actions">
            <button type="button" disabled={busy} onClick={() => void act(() => client.resubmit(instanceId))}>
              Resubmit
            </button>
          </div>
        </div>
      )}

      {reasonFor !== null && (
        <ReasonForm
          label={reasonFor === 'return' ? 'Why is it returned?' : 'Why is it cancelled?'}
          submitLabel={reasonFor === 'return' ? 'Return' : 'Cancel workflow'}
          busy={busy}
          onSubmit={(reason) =>
            void act(() => (reasonFor === 'return' ? client.returnTask(instanceId, reason) : client.cancel(instanceId, reason)))
          }
          onClose={() => setReasonFor(null)}
        />
      )}

      {actionError !== null && (
        <p className="wfr-error" role="alert">
          {actionError}
        </p>
      )}

      {allowCancel && !finished && reasonFor === null && (
        <button type="button" className="wfr-cancel" disabled={busy} onClick={() => setReasonFor('cancel')}>
          Cancel workflow
        </button>
      )}

      <h3>History</h3>
      <ol className="wfr-history">
        {history.map((entry) => (
          <HistoryItem key={entry.id} entry={entry} actorLabel={actorLabel} />
        ))}
      </ol>
    </section>
  );
}

function HistoryItem({ entry, actorLabel }: { entry: HistoryEntry; actorLabel: ActorLabel }) {
  const text = describe(entry);

  if (text === null) {
    return null;
  }

  const assignee = entry.data['assignee'];
  const reason = entry.data['reason'];

  return (
    <li>
      <span>
        {text}
        {entry.type === 'human_task.assigned' && typeof assignee === 'string' && <> {actorLabel(assignee)}</>}
        {entry.actor !== null && <> by {actorLabel(entry.actor)}</>}
      </span>
      <time dateTime={entry.occurred_at}>{new Date(entry.occurred_at).toLocaleString()}</time>
      {typeof reason === 'string' && <q>{reason}</q>}
    </li>
  );
}

interface ReasonFormProps {
  label: string;
  submitLabel: string;
  busy: boolean;
  onSubmit: (reason: string) => void;
  onClose: () => void;
}

function ReasonForm({ label, submitLabel, busy, onSubmit, onClose }: ReasonFormProps) {
  const [reason, setReason] = useState('');

  function submit(event: FormEvent): void {
    event.preventDefault();
    onSubmit(reason.trim());
  }

  return (
    <form className="wfr-reason" onSubmit={submit}>
      <label>
        {label}
        <textarea value={reason} maxLength={1000} required onChange={(event) => setReason(event.target.value)} />
      </label>
      <div className="wfr-actions">
        <button type="submit" disabled={busy || reason.trim() === ''}>
          {submitLabel}
        </button>
        <button type="button" onClick={onClose}>
          Back
        </button>
      </div>
    </form>
  );
}
