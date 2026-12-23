import { Position as Side, type Edge, type Node } from '@xyflow/react';
import type { Position, WorkflowLayout, WorkflowNode, WorkflowTransition, WorkflowVersion } from '../types';

export interface NodeData extends Record<string, unknown> {
  label: string;
  workflowNode: WorkflowNode;
}

export interface EdgeData extends Record<string, unknown> {
  transition: WorkflowTransition;
}

const COLUMN_WIDTH = 240;
const ROW_HEIGHT = 120;

const TYPE_LABELS: Record<WorkflowNode['type'], string> = {
  'core.start': 'Start',
  'core.human_task': 'Human task',
  'core.action': 'Action',
  'core.end': 'End',
  'core.parallel': 'Parallel split',
  'core.join': 'Join',
  'core.decision': 'Decision',
};

/** Convert a version and its layout to React Flow nodes and edges. */
export function toFlow(version: WorkflowVersion, layout: WorkflowLayout): { nodes: Node<NodeData>[]; edges: Edge<EdgeData>[] } {
  const fallback = autoLayout(version);

  return {
    nodes: version.nodes.map((node) => flowNode(node, layout.nodes[node.id] ?? fallback[node.id] ?? { x: 0, y: 0 })),
    edges: version.transitions.map(flowEdge),
  };
}

export function flowNode(node: WorkflowNode, position: Position): Node<NodeData> {
  return {
    id: node.id,
    type: flowNodeType(node),
    position,
    // Connect on the left and right, matching the left-to-right layout.
    sourcePosition: Side.Right,
    targetPosition: Side.Left,
    // The graph needs its start node; the palette cannot add another.
    deletable: node.type !== 'core.start',
    data: { label: nodeLabel(node), workflowNode: node },
  };
}

export function flowEdge(transition: WorkflowTransition): Edge<EdgeData> {
  const label = edgeLabel(transition);

  return {
    id: transition.id,
    source: transition.source,
    target: transition.target,
    ...(label === undefined ? {} : { label }),
    data: { transition },
  };
}

/** Read the graph back from the canvas, as the API saves it. */
export function fromFlow(nodes: Node<NodeData>[], edges: Edge<EdgeData>[]): { nodes: WorkflowNode[]; transitions: WorkflowTransition[] } {
  return {
    nodes: nodes.map((node) => node.data.workflowNode),
    transitions: edges.map((edge): WorkflowTransition => ({
      id: edge.id,
      source: edge.source,
      target: edge.target,
      type: edge.data?.transition.type ?? 'exclusive',
      configuration: edge.data?.transition.configuration ?? {},
    })),
  };
}

/** The layout of the canvas, as the API saves it. */
export function layoutOf(nodes: Node<NodeData>[], viewport: WorkflowLayout['viewport']): WorkflowLayout {
  return {
    nodes: Object.fromEntries(nodes.map((node) => [node.id, { x: node.position.x, y: node.position.y }])),
    viewport,
  };
}

/**
 * Place nodes in left-to-right columns by their longest path from the start
 * node, so every connection points forward. Used only for nodes without a
 * saved position (ADR-079).
 */
export function autoLayout(version: WorkflowVersion): Record<string, Position> {
  const depth = new Map<string, number>();
  // Loops point back by design; following them would stretch the layout.
  const forward = version.transitions.filter((transition) => !('max_iterations' in transition.configuration));

  version.nodes.filter((node) => node.type === 'core.start').forEach((node) => depth.set(node.id, 0));

  // One pass per node is enough for any path, and still ends if an
  // unfinished draft contains a cycle.
  for (let pass = 0; pass < version.nodes.length; pass++) {
    for (const { source, target } of forward) {
      const sourceDepth = depth.get(source);

      if (sourceDepth !== undefined && sourceDepth + 1 > (depth.get(target) ?? -1)) {
        depth.set(target, Math.min(sourceDepth + 1, version.nodes.length));
      }
    }
  }

  // Unreachable nodes go in one column after the rest.
  const lastColumn = Math.max(0, ...depth.values()) + 1;
  const columnOf = (id: string): number => depth.get(id) ?? lastColumn;
  const ordered = [...version.nodes].sort((a, b) => columnOf(a.id) - columnOf(b.id));

  // Each branch of a node gets its own row, so a connection that skips a
  // column does not run behind the nodes in between.
  const preferredRow = new Map<string, number>();

  for (const node of ordered) {
    const row = preferredRow.get(node.id) ?? 0;
    preferredRow.set(node.id, row);

    forward
      .filter((transition) => transition.source === node.id)
      .forEach((transition, branch) => {
        if (!preferredRow.has(transition.target)) {
          preferredRow.set(transition.target, row + branch);
        }
      });
  }

  const usedRows = new Map<number, Set<number>>();
  const positions: Record<string, Position> = {};

  for (const node of ordered) {
    const column = columnOf(node.id);
    const used = usedRows.get(column) ?? new Set<number>();
    let row = preferredRow.get(node.id) ?? 0;

    while (used.has(row)) {
      row++;
    }

    used.add(row);
    usedRows.set(column, used);
    positions[node.id] = { x: column * COLUMN_WIDTH, y: row * ROW_HEIGHT };
  }

  return positions;
}

function flowNodeType(node: WorkflowNode): string {
  if (node.type === 'core.start') {
    return 'input';
  }

  return node.type === 'core.end' ? 'output' : 'default';
}

function nodeLabel(node: WorkflowNode): string {
  const action = node.configuration['action'];
  const title = node.configuration['title'];

  if (node.type === 'core.action' && typeof action === 'string') {
    return `${TYPE_LABELS[node.type]}: ${action}`;
  }

  if (node.type === 'core.human_task' && typeof title === 'string' && title.trim() !== '') {
    return `${TYPE_LABELS[node.type]}: ${title}`;
  }

  if (node.type === 'core.join') {
    return `${TYPE_LABELS[node.type]}: ${joinSummary(node.configuration)}`;
  }

  return TYPE_LABELS[node.type];
}

function joinSummary(configuration: WorkflowNode['configuration']): string {
  if (configuration['policy'] === 'any') {
    return 'any branch';
  }

  if (configuration['policy'] === 'threshold') {
    return `${String(configuration['count'] ?? '?')} branches`;
  }

  return 'all branches';
}

function edgeLabel(transition: WorkflowTransition): string | undefined {
  const outcome = transition.configuration['outcome'];

  if (typeof outcome === 'string') {
    return outcome;
  }

  if (transition.configuration['condition'] !== undefined) {
    return 'condition';
  }

  return transition.type === 'default' ? 'otherwise' : undefined;
}
