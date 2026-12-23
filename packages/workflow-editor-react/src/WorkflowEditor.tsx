import {
  Background,
  Controls,
  ReactFlow,
  ReactFlowProvider,
  useEdgesState,
  useNodesState,
  useReactFlow,
  type Connection,
  type Edge,
  type EdgeChangeset,
  type Node,
  type NodeChangeset,
} from '@xyflow/react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { ApiError, createApiClient, type ApiClient } from './api/client';
import { errorMessage } from './api/errorMessage';
import { flowEdge, flowNode, fromFlow, layoutOf, toFlow, type EdgeData, type NodeData } from './canvas/toFlow';
import { unusedOutcome } from './editor/configuration';
import { PropertiesPanel } from './editor/PropertiesPanel';
import { Toolbar } from './editor/Toolbar';
import { uuidv7 } from './ids';
import type { Configuration, NodeType, RoleOption, TransitionType, WorkflowLayout, WorkflowVersion } from './types';

export interface WorkflowEditorProps {
  /** The package API base URL, e.g. "/api/workflow/v1". */
  apiBaseUrl: string;
  /** The public ID of the workflow version to edit. */
  versionId: string;
}

type LoadState =
  | { status: 'loading' }
  | { status: 'failed'; message: string }
  | { status: 'loaded'; version: WorkflowVersion; layout: WorkflowLayout; roles: RoleOption[] | null };

/**
 * Edits a draft workflow version on a canvas; published and retired
 * versions are shown read-only. The backend validates every change.
 */
export function WorkflowEditor({ apiBaseUrl, versionId }: WorkflowEditorProps) {
  const client = useMemo(() => createApiClient(apiBaseUrl), [apiBaseUrl]);
  const [state, setState] = useState<LoadState>({ status: 'loading' });
  const [loadCount, setLoadCount] = useState(0);

  useEffect(() => {
    let cancelled = false;
    setState({ status: 'loading' });

    // Without a roles list (none configured, or an older backend) assignees are typed.
    Promise.all([client.getVersion(versionId), client.getLayout(versionId), client.listRoles().catch(() => null)])
      .then(([version, layout, roles]) => {
        if (!cancelled) {
          setState({ status: 'loaded', version, layout, roles });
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
  }, [client, versionId, loadCount]);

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

  return (
    <ReactFlowProvider>
      {/* A new key after a reload starts the editor from the loaded data. */}
      <Editor
        key={loadCount}
        client={client}
        initialVersion={state.version}
        layout={state.layout}
        roles={state.roles}
        onReload={() => setLoadCount((count) => count + 1)}
      />
    </ReactFlowProvider>
  );
}

interface EditorProps {
  client: ApiClient;
  initialVersion: WorkflowVersion;
  layout: WorkflowLayout;
  roles: RoleOption[] | null;
  onReload: () => void;
}

type Message = { kind: 'success' | 'error'; text: string; conflict?: boolean };

function Editor({ client, initialVersion, layout, roles, onReload }: EditorProps) {
  const initial = useMemo(() => toFlow(initialVersion, layout), [initialVersion, layout]);
  const [nodes, setNodes, applyNodeChanges] = useNodesState<Node<NodeData>>(initial.nodes);
  const [edges, setEdges, applyEdgeChanges] = useEdgesState<Edge<EdgeData>>(initial.edges);
  const [version, setVersion] = useState(initialVersion);
  const [dirty, setDirty] = useState(false);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState<Message | null>(null);
  const [invalidFields, setInvalidFields] = useState<ReadonlySet<string>>(new Set());
  const canvas = useRef<HTMLDivElement>(null);
  const { screenToFlowPosition, getViewport, deleteElements } = useReactFlow<Node<NodeData>, Edge<EdgeData>>();

  const readOnly = version.status !== 'draft';
  const selectedNode = nodes.find((node) => node.selected);
  const humanTasks = nodes
    .filter((node) => node.data.workflowNode.type === 'core.human_task')
    .map((node) => {
      const title = node.data.workflowNode.configuration['title'];

      return { id: node.id, title: typeof title === 'string' && title !== '' ? title : 'Untitled human task' };
    });
  const selectedEdge = selectedNode === undefined ? edges.find((edge) => edge.selected) : undefined;
  const edgeSource = nodes.find((node) => node.id === selectedEdge?.source);

  // Selecting is not a change worth saving; removing and moving are.
  function onNodesChange(changes: NodeChangeset<Node<NodeData>>): void {
    const removed = changes.getByType('remove').length > 0;
    const moved = changes.getByType('position').some((change) => change.dragging === false);
    applyNodeChanges(changes);

    if (removed || moved) {
      setDirty(true);
    }
  }

  function onEdgesChange(changes: EdgeChangeset<Edge<EdgeData>>): void {
    const removed = changes.getByType('remove').length > 0;
    applyEdgeChanges(changes);

    if (removed) {
      setDirty(true);
    }
  }

  function onConnect(connection: Connection): void {
    const source = nodes.find((node) => node.id === connection.source)?.data.workflowNode;
    const outcome = unusedOutcome(source, fromFlow(nodes, edges).transitions);
    const configuration = outcome === undefined ? {} : { outcome };
    // Every connection of a parallel split starts a branch (ADR-084).
    const type: TransitionType = source?.type === 'core.parallel' ? 'parallel' : 'exclusive';
    const edge = flowEdge({ id: uuidv7(), source: connection.source, target: connection.target, type, configuration });
    setEdges((current) => [...current, edge]);
    setDirty(true);
  }

  function addNode(type: NodeType): void {
    const bounds = canvas.current?.getBoundingClientRect();
    const center = screenToFlowPosition({
      x: (bounds?.left ?? 0) + (bounds?.width ?? 0) / 2,
      y: (bounds?.top ?? 0) + (bounds?.height ?? 0) / 2,
    });
    // Offset each new node a little so they do not stack exactly.
    const offset = (nodes.length % 5) * 24;
    const node = { ...flowNode({ id: uuidv7(), type, configuration: {} }, { x: center.x + offset, y: center.y + offset }), selected: true };

    setNodes((current) => [...current.map((item) => ({ ...item, selected: false })), node]);
    setEdges((current) => current.map((item) => ({ ...item, selected: false })));
    setDirty(true);
  }

  function changeNode(configuration: Configuration): void {
    if (selectedNode === undefined) {
      return;
    }

    const changed = { ...flowNode({ ...selectedNode.data.workflowNode, configuration }, selectedNode.position), selected: true };
    setNodes((current) => current.map((node) => (node.id === changed.id ? changed : node)));
    setDirty(true);
  }

  function changeEdge(type: TransitionType, configuration: Configuration): void {
    if (selectedEdge === undefined) {
      return;
    }

    const changed = {
      ...flowEdge({ id: selectedEdge.id, source: selectedEdge.source, target: selectedEdge.target, type, configuration }),
      selected: true,
    };
    setEdges((current) => current.map((edge) => (edge.id === changed.id ? changed : edge)));
    setDirty(true);
  }

  function deleteSelected(): void {
    void deleteElements({
      nodes: selectedNode === undefined ? [] : [selectedNode],
      edges: selectedEdge === undefined ? [] : [selectedEdge],
    });
  }

  const onValidityChange = useCallback((field: string, valid: boolean) => {
    setInvalidFields((current) => {
      if (valid !== current.has(field)) {
        return current;
      }

      const next = new Set(current);

      if (valid) {
        next.delete(field);
      } else {
        next.add(field);
      }

      return next;
    });
  }, []);

  async function run(action: () => Promise<string>): Promise<void> {
    setBusy(true);
    setMessage(null);

    try {
      setMessage({ kind: 'success', text: await action() });
    } catch (error: unknown) {
      const conflict = error instanceof ApiError && error.problem.code === 'workflow_version_conflict';
      setMessage({ kind: 'error', text: errorMessage(error), conflict });
    } finally {
      setBusy(false);
    }
  }

  const save = () =>
    run(async () => {
      const graph = fromFlow(nodes, edges);
      const saved = await client.saveGraph(version.id, version.revision, graph.nodes, graph.transitions);
      await client.saveLayout(version.id, layoutOf(nodes, getViewport()));
      setVersion(saved);
      setDirty(false);

      return 'Saved.';
    });

  const validate = () =>
    run(async () => {
      await client.validate(version.id);

      return 'The draft is valid and can be published.';
    });

  const publish = () => {
    if (!window.confirm(`Publish version ${version.number}? A published version can no longer be edited.`)) {
      return;
    }

    void run(async () => {
      setVersion(await client.publish(version.id));

      return `Version ${version.number} is published.`;
    });
  };

  const reload = () => {
    if (!dirty || window.confirm('Reload the saved version? Your unsaved changes will be lost.')) {
      onReload();
    }
  };

  return (
    <div className="wfe-editor">
      <Toolbar
        number={version.number}
        status={version.status}
        readOnly={readOnly}
        dirty={dirty}
        busy={busy}
        hasStart={nodes.some((node) => node.data.workflowNode.type === 'core.start')}
        canSave={invalidFields.size === 0}
        onAdd={addNode}
        onSave={() => void save()}
        onValidate={() => void validate()}
        onPublish={publish}
      />
      {message !== null && (
        <div className={`wfe-banner wfe-banner-${message.kind}`} role={message.kind === 'error' ? 'alert' : 'status'}>
          {message.text}
          {message.conflict === true && (
            <button type="button" onClick={reload}>
              Reload
            </button>
          )}
        </div>
      )}
      <div className="wfe-body">
        <div className="wfe-canvas" ref={canvas}>
          <ReactFlow<Node<NodeData>, Edge<EdgeData>>
            nodes={nodes}
            edges={edges}
            onNodesChange={onNodesChange}
            onEdgesChange={onEdgesChange}
            onConnect={onConnect}
            defaultViewport={layout.viewport}
            // Without a saved layout, show the whole graph instead of the origin.
            fitView={Object.keys(layout.nodes).length === 0}
            fitViewOptions={{ padding: 0.2, maxZoom: 1 }}
            nodesDraggable={!readOnly}
            nodesConnectable={!readOnly}
            deleteKeyCode={readOnly ? null : ['Delete', 'Backspace']}
          >
            <Background />
            <Controls showInteractive={false} />
          </ReactFlow>
        </div>
        <PropertiesPanel
          key={selectedNode?.id ?? selectedEdge?.id ?? 'none'}
          node={selectedNode}
          edge={selectedEdge}
          edgeSource={edgeSource}
          readOnly={readOnly}
          humanTasks={humanTasks}
          roles={roles}
          onNodeChange={changeNode}
          onEdgeChange={changeEdge}
          onDelete={deleteSelected}
          onValidityChange={onValidityChange}
        />
      </div>
    </div>
  );
}
