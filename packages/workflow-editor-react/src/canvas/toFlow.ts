import type { Edge, Node } from '@xyflow/react';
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
};

/** Convert a version and its layout to React Flow nodes and edges. */
export function toFlow(version: WorkflowVersion, layout: WorkflowLayout): { nodes: Node<NodeData>[]; edges: Edge<EdgeData>[] } {
  const fallback = autoLayout(version);

  const nodes = version.nodes.map((node): Node<NodeData> => ({
    id: node.id,
    type: flowNodeType(node),
    position: layout.nodes[node.id] ?? fallback[node.id] ?? { x: 0, y: 0 },
    data: { label: nodeLabel(node), workflowNode: node },
  }));

  const edges = version.transitions.map((transition): Edge<EdgeData> => {
    const label = edgeLabel(transition);

    return {
      id: transition.id,
      source: transition.source,
      target: transition.target,
      ...(label === undefined ? {} : { label }),
      data: { transition },
    };
  });

  return { nodes, edges };
}

/**
 * Place nodes in left-to-right columns by their distance from the start
 * node. Used only for nodes without a saved position (ADR-079).
 */
export function autoLayout(version: WorkflowVersion): Record<string, Position> {
  const depth = new Map<string, number>();
  const outgoing = new Map<string, string[]>();

  for (const transition of version.transitions) {
    outgoing.set(transition.source, [...(outgoing.get(transition.source) ?? []), transition.target]);
  }

  const queue = version.nodes.filter((node) => node.type === 'core.start').map((node) => node.id);
  queue.forEach((id) => depth.set(id, 0));

  // Breadth-first, so loops back to earlier nodes never move them.
  while (queue.length > 0) {
    const id = queue.shift() as string;

    for (const target of outgoing.get(id) ?? []) {
      if (!depth.has(target)) {
        depth.set(target, (depth.get(id) ?? 0) + 1);
        queue.push(target);
      }
    }
  }

  const rowsUsed = new Map<number, number>();
  const positions: Record<string, Position> = {};

  for (const node of version.nodes) {
    // Unreachable nodes go in one column after the rest.
    const column = depth.get(node.id) ?? Math.max(0, ...depth.values()) + 1;
    const row = rowsUsed.get(column) ?? 0;
    rowsUsed.set(column, row + 1);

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

  if (node.type === 'core.action' && typeof action === 'string') {
    return `${TYPE_LABELS[node.type]}: ${action}`;
  }

  return TYPE_LABELS[node.type];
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
