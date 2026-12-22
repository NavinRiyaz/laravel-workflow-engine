import { useMemo, useState } from 'react';
import { createApiClient } from './api/client';
import { VersionList } from './designer/VersionList';
import { WorkflowList } from './designer/WorkflowList';
import { WorkflowEditor } from './WorkflowEditor';

export interface WorkflowDesignerProps {
  /** The package API base URL, e.g. "/api/workflow/v1". */
  apiBaseUrl: string;
  /** Open on this workflow's versions instead of the workflow list. */
  workflowKey?: string;
}

type Screen =
  | { name: 'workflows' }
  | { name: 'versions'; workflowKey: string }
  | { name: 'editor'; workflowKey: string; versionId: string };

/**
 * The whole designer: workflows, their versions, and the editor. It moves
 * between screens itself, so it needs no router in the host app.
 */
export function WorkflowDesigner({ apiBaseUrl, workflowKey }: WorkflowDesignerProps) {
  const client = useMemo(() => createApiClient(apiBaseUrl), [apiBaseUrl]);
  const [screen, setScreen] = useState<Screen>(
    workflowKey === undefined ? { name: 'workflows' } : { name: 'versions', workflowKey },
  );

  if (screen.name === 'workflows') {
    return (
      <div className="wfe-designer">
        <WorkflowList client={client} onOpen={(key) => setScreen({ name: 'versions', workflowKey: key })} />
      </div>
    );
  }

  const toWorkflows = (
    <button type="button" className="wfe-link" onClick={() => setScreen({ name: 'workflows' })}>
      ← Workflows
    </button>
  );

  if (screen.name === 'versions') {
    return (
      <div className="wfe-designer">
        <nav className="wfe-breadcrumbs">{toWorkflows}</nav>
        <VersionList
          client={client}
          workflowKey={screen.workflowKey}
          onOpen={(versionId) => setScreen({ name: 'editor', workflowKey: screen.workflowKey, versionId })}
        />
      </div>
    );
  }

  return (
    <div className="wfe-designer wfe-designer-editor">
      <nav className="wfe-breadcrumbs">
        {toWorkflows}
        <span aria-hidden="true">/</span>
        <button type="button" className="wfe-link" onClick={() => setScreen({ name: 'versions', workflowKey: screen.workflowKey })}>
          ← Versions
        </button>
      </nav>
      <WorkflowEditor apiBaseUrl={apiBaseUrl} versionId={screen.versionId} />
    </div>
  );
}
