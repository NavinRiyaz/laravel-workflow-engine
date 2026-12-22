import { Background, Controls, ReactFlow, type Edge, type Node } from '@xyflow/react';
import { useEffect, useMemo, useState } from 'react';
import { ApiError, createApiClient } from './api/client';
import { toFlow, type EdgeData, type NodeData } from './canvas/toFlow';
import type { WorkflowLayout, WorkflowVersion } from './types';

export interface WorkflowEditorProps {
  /** The package API base URL, e.g. "/api/workflow/v1". */
  apiBaseUrl: string;
  /** The public ID of the workflow version to show. */
  versionId: string;
}

type LoadState =
  | { status: 'loading' }
  | { status: 'failed'; message: string }
  | { status: 'loaded'; version: WorkflowVersion; layout: WorkflowLayout };

/** Shows a workflow version on a canvas. Editing comes in a later version. */
export function WorkflowEditor({ apiBaseUrl, versionId }: WorkflowEditorProps) {
  const client = useMemo(() => createApiClient(apiBaseUrl), [apiBaseUrl]);
  const [state, setState] = useState<LoadState>({ status: 'loading' });

  useEffect(() => {
    let cancelled = false;
    setState({ status: 'loading' });

    Promise.all([client.getVersion(versionId), client.getLayout(versionId)])
      .then(([version, layout]) => {
        if (!cancelled) {
          setState({ status: 'loaded', version, layout });
        }
      })
      .catch((error: unknown) => {
        if (!cancelled) {
          setState({ status: 'failed', message: errorMessage(error) });
        }
      });

    // Ignore a response for a version that is no longer shown.
    return () => {
      cancelled = true;
    };
  }, [client, versionId]);

  if (state.status === 'loading') {
    return <div className="wfe-message">Loading workflow…</div>;
  }

  if (state.status === 'failed') {
    return (
      <div className="wfe-message wfe-error" role="alert">
        {state.message}
      </div>
    );
  }

  return <Canvas version={state.version} layout={state.layout} />;
}

function Canvas({ version, layout }: { version: WorkflowVersion; layout: WorkflowLayout }) {
  const { nodes, edges } = useMemo(() => toFlow(version, layout), [version, layout]);

  return (
    <div className="wfe-editor">
      <header className="wfe-toolbar">
        Version {version.number} <span className={`wfe-status wfe-status-${version.status}`}>{version.status}</span>
      </header>
      <div className="wfe-canvas">
        <ReactFlow<Node<NodeData>, Edge<EdgeData>>
          nodes={nodes}
          edges={edges}
          defaultViewport={layout.viewport}
          nodesDraggable={false}
          nodesConnectable={false}
          elementsSelectable={false}
        >
          <Background />
          <Controls showInteractive={false} />
        </ReactFlow>
      </div>
    </div>
  );
}

function errorMessage(error: unknown): string {
  if (error instanceof ApiError) {
    return error.problem.detail;
  }

  return 'The workflow could not be loaded. Check your connection and try again.';
}
