import { describe, expect, it } from 'vitest';
import { emptyLayout, reviewVersion } from '../test/fixtures';
import { autoLayout, fromFlow, layoutOf, toFlow } from './toFlow';

describe('toFlow', () => {
  it('converts nodes and transitions with readable labels', () => {
    const { nodes, edges } = toFlow(reviewVersion(), emptyLayout());

    expect(nodes.map((node) => [node.id, node.type, node.data.label])).toEqual([
      ['start', 'input', 'Start'],
      ['review', 'default', 'Human task'],
      ['notify', 'default', 'Action: documents.notify'],
      ['end', 'output', 'End'],
    ]);
    expect(edges.map((edge) => [edge.source, edge.target, edge.label])).toEqual([
      ['start', 'review', undefined],
      ['review', 'notify', 'approved'],
      ['review', 'end', 'rejected'],
      ['notify', 'end', undefined],
    ]);
  });

  it('shows a human task title on its node', () => {
    const version = reviewVersion();
    version.nodes[1] = { id: 'review', type: 'core.human_task', configuration: { title: 'Clerk review', outcomes: ['approved', 'rejected'] } };

    expect(toFlow(version, emptyLayout()).nodes[1]?.data.label).toBe('Human task: Clerk review');
  });

  it('uses saved positions and places only the other nodes automatically', () => {
    const layout = { ...emptyLayout(), nodes: { review: { x: 500, y: 60 } } };

    const { nodes } = toFlow(reviewVersion(), layout);

    expect(nodes.find((node) => node.id === 'review')?.position).toEqual({ x: 500, y: 60 });
    expect(nodes.find((node) => node.id === 'start')?.position).toEqual({ x: 0, y: 0 });
  });

  it('labels conditional and fallback transitions', () => {
    const version = reviewVersion();
    version.transitions = [
      { id: 'c', source: 'start', target: 'review', type: 'exclusive', configuration: { condition: { field: 'cost', operator: 'greater_than', value: 5 } } },
      { id: 'f', source: 'start', target: 'end', type: 'default', configuration: {} },
    ];

    expect(toFlow(version, emptyLayout()).edges.map((edge) => edge.label)).toEqual(['condition', 'otherwise']);
  });
});

describe('autoLayout', () => {
  it('places each node after every node that leads to it, with each branch on its own row', () => {
    expect(autoLayout(reviewVersion())).toEqual({
      start: { x: 0, y: 0 },
      review: { x: 240, y: 0 },
      notify: { x: 480, y: 0 },
      end: { x: 720, y: 120 },
    });
  });

  it('never places two nodes in the same spot', () => {
    const version = reviewVersion();
    version.nodes.push({ id: 'archive', type: 'core.action', configuration: {} });
    version.transitions.push({ id: 't5', source: 'review', target: 'archive', type: 'exclusive', configuration: {} });

    const positions = Object.values(autoLayout(version)).map(({ x, y }) => `${x},${y}`);

    expect(new Set(positions).size).toBe(positions.length);
  });

  it('ignores loops back to earlier nodes', () => {
    const version = reviewVersion();
    version.transitions.push({ id: 'loop', source: 'notify', target: 'review', type: 'exclusive', configuration: { outcome: 'changes', max_iterations: 3 } });

    expect(autoLayout(version)['review']).toEqual({ x: 240, y: 0 });
  });

  it('still places every node when an unfinished draft has a cycle', () => {
    const version = reviewVersion();
    version.transitions.push({ id: 'cycle', source: 'notify', target: 'review', type: 'exclusive', configuration: {} });

    expect(Object.keys(autoLayout(version))).toEqual(['start', 'review', 'notify', 'end']);
  });

  it('puts unreachable nodes in a column after the rest', () => {
    const version = reviewVersion();
    version.nodes.push({ id: 'orphan', type: 'core.action', configuration: {} });

    expect(autoLayout(version)['orphan']).toEqual({ x: 960, y: 0 });
  });
});

describe('fromFlow and layoutOf', () => {
  it('reads back the same graph the canvas was built from', () => {
    const version = reviewVersion();
    const { nodes, edges } = toFlow(version, emptyLayout());

    expect(fromFlow(nodes, edges)).toEqual({ nodes: version.nodes, transitions: version.transitions });
  });

  it('collects node positions and the viewport', () => {
    const { nodes } = toFlow(reviewVersion(), emptyLayout());

    const layout = layoutOf(nodes, { x: 5, y: 6, zoom: 2 });

    expect(layout.nodes['review']).toEqual({ x: 240, y: 0 });
    expect(layout.viewport).toEqual({ x: 5, y: 6, zoom: 2 });
  });

  it('never lets the start node be deleted', () => {
    const { nodes } = toFlow(reviewVersion(), emptyLayout());

    expect(nodes.map((node) => node.deletable)).toEqual([false, true, true, true]);
  });
});
