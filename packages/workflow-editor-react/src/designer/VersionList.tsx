import { useEffect, useState } from 'react';
import type { ApiClient } from '../api/client';
import { errorMessage } from '../api/errorMessage';
import type { VersionSummary } from '../types';

interface VersionListProps {
  client: ApiClient;
  workflowKey: string;
  onOpen: (versionId: string) => void;
}

/** One workflow's versions, newest first, with a button for a new draft. */
export function VersionList({ client, workflowKey, onOpen }: VersionListProps) {
  const [versions, setVersions] = useState<VersionSummary[] | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    let cancelled = false;

    client
      .listVersions(workflowKey)
      .then((loaded) => {
        if (!cancelled) {
          setVersions(loaded);
        }
      })
      .catch((caught: unknown) => {
        if (!cancelled) {
          setError(errorMessage(caught));
        }
      });

    return () => {
      cancelled = true;
    };
  }, [client, workflowKey]);

  function createDraft(): void {
    setBusy(true);
    setError(null);

    client
      .createDraft(workflowKey)
      .then((draft) => onOpen(draft.id))
      .catch((caught: unknown) => {
        setError(errorMessage(caught));
        setBusy(false);
      });
  }

  return (
    <section className="wfe-screen" aria-label="Versions">
      <header className="wfe-screen-header">
        <h2>
          Versions of <code>{workflowKey}</code>
        </h2>
        <button type="button" onClick={createDraft} disabled={busy}>
          New draft
        </button>
      </header>

      {error !== null && (
        <p className="wfe-error" role="alert">
          {error}
        </p>
      )}

      {versions === null && error === null && <p className="wfe-hint">Loading…</p>}
      {versions !== null && versions.length === 0 && <p className="wfe-hint">No versions yet. Create the first draft.</p>}
      {versions !== null && versions.length > 0 && (
        <table className="wfe-table">
          <thead>
            <tr>
              <th>Version</th>
              <th>Status</th>
              <th>Last changed</th>
              <th />
            </tr>
          </thead>
          <tbody>
            {versions.map((version) => (
              <tr key={version.id}>
                <td>{version.number}</td>
                <td>
                  <span className={`wfe-status wfe-status-${version.status}`}>{version.status}</span>
                </td>
                <td>{new Date(version.updated_at).toLocaleString()}</td>
                <td>
                  <button type="button" onClick={() => onOpen(version.id)}>
                    {version.status === 'draft' ? 'Edit' : 'View'}
                  </button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}
    </section>
  );
}
