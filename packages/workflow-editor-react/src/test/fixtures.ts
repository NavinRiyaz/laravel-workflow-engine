import type { WorkflowLayout, WorkflowVersion } from '../types';

/** Start → review (approved / rejected) → end, with a loop back for changes. */
export function reviewVersion(): WorkflowVersion {
  return {
    id: 'version-1',
    workflow_id: 'workflow-1',
    number: 3,
    status: 'draft',
    revision: 2,
    nodes: [
      { id: 'start', type: 'core.start', configuration: {} },
      { id: 'review', type: 'core.human_task', configuration: { outcomes: ['approved', 'rejected'] } },
      { id: 'notify', type: 'core.action', configuration: { action: 'documents.notify' } },
      { id: 'end', type: 'core.end', configuration: {} },
    ],
    transitions: [
      { id: 't1', source: 'start', target: 'review', type: 'exclusive', configuration: {} },
      { id: 't2', source: 'review', target: 'notify', type: 'exclusive', configuration: { outcome: 'approved' } },
      { id: 't3', source: 'review', target: 'end', type: 'exclusive', configuration: { outcome: 'rejected' } },
      { id: 't4', source: 'notify', target: 'end', type: 'exclusive', configuration: {} },
    ],
  };
}

export function emptyLayout(): WorkflowLayout {
  return { nodes: {}, viewport: { x: 0, y: 0, zoom: 1 } };
}
