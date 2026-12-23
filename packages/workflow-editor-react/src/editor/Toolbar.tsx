import type { NodeType, VersionStatus } from '../types';

interface ToolbarProps {
  number: number;
  status: VersionStatus;
  readOnly: boolean;
  dirty: boolean;
  busy: boolean;
  /** A new workflow's first draft is empty and needs its start node. */
  hasStart: boolean;
  canSave: boolean;
  onAdd: (type: NodeType) => void;
  onSave: () => void;
  onValidate: () => void;
  onPublish: () => void;
}

const PALETTE: Array<[NodeType, string]> = [
  ['core.human_task', 'Human task'],
  ['core.action', 'Action'],
  ['core.end', 'End'],
  ['core.decision', 'Decision'],
  ['core.parallel', 'Parallel split'],
  ['core.join', 'Join'],
];

export function Toolbar({ number, status, readOnly, dirty, busy, hasStart, canSave, onAdd, onSave, onValidate, onPublish }: ToolbarProps) {
  const palette: Array<[NodeType, string]> = hasStart ? PALETTE : [['core.start', 'Start'], ...PALETTE];

  return (
    <header className="wfe-toolbar">
      <span>
        Version {number} <span className={`wfe-status wfe-status-${status}`}>{status}</span>
      </span>
      {!readOnly && (
        <>
          <span className="wfe-palette" role="group" aria-label="Add a node">
            {palette.map(([type, label]) => (
              <button key={type} type="button" onClick={() => onAdd(type)}>
                + {label}
              </button>
            ))}
          </span>
          <span className="wfe-actions">
            {dirty && <span className="wfe-dirty">Unsaved changes</span>}
            <button type="button" onClick={onSave} disabled={busy || !dirty || !canSave}>
              Save
            </button>
            {/* The backend checks the saved draft, so these wait for a save. */}
            <button type="button" onClick={onValidate} disabled={busy || dirty}>
              Validate
            </button>
            <button type="button" onClick={onPublish} disabled={busy || dirty}>
              Publish
            </button>
          </span>
        </>
      )}
    </header>
  );
}
