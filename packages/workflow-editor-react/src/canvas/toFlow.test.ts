import { describe, expect, it } from 'vitest';
import { emptyLayout, reviewVersion } from '../test/fixtures';
import { autoLayout, toFlow } from './toFlow';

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
  it('places nodes in columns by their distance from the start node', () => {
    expect(autoLayout(reviewVersion())).toEqual({
      start: { x: 0, y: 0 },
      review: { x: 240, y: 0 },
      notify: { x: 480, y: 0 },
      end: { x: 480, y: 120 },
    });
  });

  it('keeps a loop target in its first column', () => {
    const version = reviewVersion();
    version.transitions.push({ id: 'loop', source: 'notify', target: 'review', type: 'exclusive', configuration: {} });

    expect(autoLayout(version)['review']).toEqual({ x: 240, y: 0 });
  });

  it('puts unreachable nodes in a column after the rest', () => {
    const version = reviewVersion();
    version.nodes.push({ id: 'orphan', type: 'core.action', configuration: {} });

    expect(autoLayout(version)['orphan']).toEqual({ x: 720, y: 0 });
  });
});
