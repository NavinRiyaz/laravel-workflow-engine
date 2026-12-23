import { useEffect, useMemo, useState, type FormEvent, type ReactNode } from 'react';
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
  /** Show Reassign and Add assignee; the backend still checks the workflow.reassign Gate. */
  allowReassign?: boolean;
}

type FormKind = 'return' | 'cancel' | 'delegate' | 'reassign' | 'add';

const FORMS: Record<FormKind, { label: string; submitLabel: string; person: string | null }> = {
  return: { label: 'Why is it returned?', submitLabel: 'Return', person: null },
  cancel: { label: 'Why is it cancelled?', submitLabel: 'Cancel workflow', person: null },
  delegate: { label: 'Why are you delegating it?', submitLabel: 'Delegate', person: 'Delegate to (user ID)' },
  reassign: { label: 'Why is it reassigned?', submitLabel: 'Reassign', person: 'Reassign to (user ID)' },
  add: { label: 'Why is someone added?', submitLabel: 'Add assignee', person: 'Assignee (user ID)' },
};

const FINISHED = ['completed', 'failed', 'cancelled'];

/** One workflow: its status, the waiting task with its actions, and its history. */
export function WorkflowInstance({
  apiBaseUrl,
  instanceId,
  subjectLabel = defaultSubjectLabel,
  actorLabel = defaultActorLabel,
  allowCancel = false,
  allowReassign = false,
}: WorkflowInstanceProps) {
  const client = useMemo(() => createApiClient(apiBaseUrl), [apiBaseUrl]);
  const [instance, setInstance] = useState<Instance | null>(null);
  const [history, setHistory] = useState<HistoryEntry[]>([]);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [actionError, setActionError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [form, setForm] = useState<FormKind | null>(null);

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
      setForm(null);
      setHistory(await client.getHistory(instanceId));
    } catch (caught) {
      setActionError(errorMessage(caught));
    } finally {
      setBusy(false);
    }
  }

  function submitForm(kind: FormKind, { reason, person, from }: FormValues): void {
    void act(() => {
      switch (kind) {
        case 'return':
          return client.returnTask(instanceId, reason);
        case 'cancel':
          return client.cancel(instanceId, reason);
        case 'delegate':
          return client.delegate(instanceId, person, reason);
        case 'reassign':
          return client.reassign(instanceId, from, person, reason);
        case 'add':
          return client.addAssignee(instanceId, person, reason);
      }
    });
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
          {task.on_behalf_of !== null && <p className="wfr-meta">On behalf of {actorLabel(task.on_behalf_of)}</p>}
          {form !== null ? null : task.assigned_to_me ? (
            <div className="wfr-actions">
              {task.outcomes.map((outcome) => (
                <button key={outcome} type="button" disabled={busy} onClick={() => decide(outcome)}>
                  {humanize(outcome)}
                </button>
              ))}
              <button type="button" disabled={busy} onClick={() => setForm('return')}>
                Return for clarification
              </button>
              {task.on_behalf_of === null && (
                <button type="button" disabled={busy} onClick={() => setForm('delegate')}>
                  Delegate
                </button>
              )}
            </div>
          ) : task.delegated_by_me ? (
            <div className="wfr-actions">
              <p className="wfr-hint">You delegated this task.</p>
              <button type="button" disabled={busy} onClick={() => void act(() => client.takeBack(instanceId))}>
                Take back
              </button>
            </div>
          ) : (
            <p className="wfr-hint">This task is waiting for someone else.</p>
          )}
          {allowReassign && form === null && (
            <div className="wfr-actions wfr-admin">
              <button type="button" disabled={busy || task.assignees.length === 0} onClick={() => setForm('reassign')}>
                Reassign
              </button>
              <button type="button" disabled={busy} onClick={() => setForm('add')}>
                Add assignee
              </button>
            </div>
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

      {form !== null && (
        <ActionForm
          key={form}
          {...FORMS[form]}
          assignees={form === 'reassign' ? (task?.assignees ?? []) : null}
          actorLabel={actorLabel}
          busy={busy}
          onSubmit={(values) => submitForm(form, values)}
          onClose={() => setForm(null)}
        />
      )}

      {actionError !== null && (
        <p className="wfr-error" role="alert">
          {actionError}
        </p>
      )}

      {allowCancel && !finished && form === null && (
        <button type="button" className="wfr-cancel" disabled={busy} onClick={() => setForm('cancel')}>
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

  const person = (key: string) => {
    const value = entry.data[key];

    return typeof value === 'string' ? actorLabel(value) : null;
  };
  const reason = entry.data['reason'];
  const onBehalfOf = person('on_behalf_of');

  return (
    <li>
      <span>
        {text}
        {(entry.type === 'human_task.assigned' || entry.type === 'human_task.assignee_added' || entry.type === 'human_task.assignee_excluded') && (
          <> {person('assignee')}</>
        )}
        {entry.type === 'human_task.reassigned' && (
          <>
            {' '}
            from {person('from')} to {person('to')}
          </>
        )}
        {entry.type === 'human_task.delegated' && <> to {person('to')}</>}
        {entry.type === 'human_task.delegation_revoked' && <> from {person('from')}</>}
        {entry.actor !== null && <> by {actorLabel(entry.actor)}</>}
        {onBehalfOf !== null && <> on behalf of {onBehalfOf}</>}
      </span>
      <time dateTime={entry.occurred_at}>{new Date(entry.occurred_at).toLocaleString()}</time>
      {typeof reason === 'string' && <q>{reason}</q>}
    </li>
  );
}

interface FormValues {
  reason: string;
  /** The user ID entered, for delegate, reassign and add. */
  person: string;
  /** The assignee chosen to reassign from. */
  from: string;
}

interface ActionFormProps {
  label: string;
  submitLabel: string;
  /** The label of the user ID field, or null when the form only asks for a reason. */
  person: string | null;
  /** Current assignees to reassign from, or null when not reassigning. */
  assignees: string[] | null;
  actorLabel: ActorLabel;
  busy: boolean;
  onSubmit: (values: FormValues) => void;
  onClose: () => void;
}

function ActionForm({ label, submitLabel, person, assignees, actorLabel, busy, onSubmit, onClose }: ActionFormProps) {
  const [reason, setReason] = useState('');
  const [personId, setPersonId] = useState('');
  const [from, setFrom] = useState(assignees?.[0] ?? '');
  const incomplete = reason.trim() === '' || (person !== null && personId.trim() === '');

  function submit(event: FormEvent): void {
    event.preventDefault();
    onSubmit({ reason: reason.trim(), person: personId.trim(), from });
  }

  return (
    <form className="wfr-reason" onSubmit={submit}>
      {assignees !== null && (
        <label>
          Reassign from
          <select value={from} onChange={(event) => setFrom(event.target.value)}>
            {assignees.map((assignee) => (
              <option key={assignee} value={assignee}>
                {/* Options must be text, so the host's label is used only when it is a string. */}
                {labelText(actorLabel(assignee), assignee)}
              </option>
            ))}
          </select>
        </label>
      )}
      {person !== null && (
        <label>
          {person}
          <input value={personId} maxLength={255} required onChange={(event) => setPersonId(event.target.value)} />
        </label>
      )}
      <label>
        {label}
        <textarea value={reason} maxLength={1000} required onChange={(event) => setReason(event.target.value)} />
      </label>
      <div className="wfr-actions">
        <button type="submit" disabled={busy || incomplete}>
          {submitLabel}
        </button>
        <button type="button" onClick={onClose}>
          Back
        </button>
      </div>
    </form>
  );
}

function labelText(label: ReactNode, fallback: string): string {
  return typeof label === 'string' ? label : fallback;
}
