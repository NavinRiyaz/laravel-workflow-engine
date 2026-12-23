import type { Edge, Node } from '@xyflow/react';
import type { EdgeData, NodeData } from '../canvas/toFlow';
import type { Configuration, TransitionType } from '../types';
import { withKey } from './configuration';
import { JsonField, ListField, SelectField, TextField } from './fields';

interface PropertiesPanelProps {
  node: Node<NodeData> | undefined;
  edge: Edge<EdgeData> | undefined;
  /** The source node of the selected connection, for its outcomes. */
  edgeSource: Node<NodeData> | undefined;
  readOnly: boolean;
  onNodeChange: (configuration: Configuration) => void;
  onEdgeChange: (type: TransitionType, configuration: Configuration) => void;
  onDelete: () => void;
  onValidityChange: (field: string, valid: boolean) => void;
}

const RESUBMISSION_OPTIONS: Array<[string, string]> = [
  ['previous_assignee', 'The officer who returned it'],
  ['node_assignment', 'The task’s assignees again'],
  ['specific_assignee', 'A specific assignee'],
];

const TRANSITION_TYPES: Array<[string, string]> = [
  ['exclusive', 'Normal or conditional'],
  ['default', 'Fallback (otherwise)'],
];

/** Edits the configuration of the selected node or connection. */
export function PropertiesPanel(props: PropertiesPanelProps) {
  const { node, edge, readOnly } = props;

  if (node === undefined && edge === undefined) {
    return (
      <aside className="wfe-panel">
        <p className="wfe-hint">Select a node or connection to see its properties.</p>
      </aside>
    );
  }

  const deletable = node?.deletable !== false;

  return (
    <aside className="wfe-panel" aria-label="Properties">
      <fieldset disabled={readOnly}>
        {node !== undefined && <NodeFields {...props} node={node} />}
        {edge !== undefined && <EdgeFields {...props} edge={edge} />}
        {!readOnly && deletable && (
          <button type="button" className="wfe-danger" onClick={props.onDelete}>
            Delete
          </button>
        )}
      </fieldset>
    </aside>
  );
}

function NodeFields({ node, onNodeChange, onValidityChange }: PropertiesPanelProps & { node: Node<NodeData> }) {
  const { type, configuration } = node.data.workflowNode;
  const set = (key: string, value: unknown) => onNodeChange(withKey(configuration, key, value));

  if (type === 'core.action') {
    return (
      <>
        <h3>Action</h3>
        <TextField label="Action ID" value={configuration['action']} onChange={(value) => set('action', value)} />
      </>
    );
  }

  if (type === 'core.human_task') {
    const policy = typeof configuration['resubmission_assignment'] === 'string' ? configuration['resubmission_assignment'] : 'previous_assignee';

    return (
      <>
        <h3>Human task</h3>
        <TextField label="Title" value={configuration['title']} onChange={(value) => set('title', value)} />
        <ListField label="Outcomes (comma-separated)" value={configuration['outcomes']} onChange={(value) => set('outcomes', value)} />
        <JsonField
          label="Assignees (JSON)"
          value={configuration['assignees']}
          onChange={(value) => set('assignees', value)}
          onValidityChange={(valid) => onValidityChange(`${node.id}:assignees`, valid)}
        />
        <SelectField
          label="After resubmission, assign to"
          value={policy}
          options={RESUBMISSION_OPTIONS}
          onChange={(value) => set('resubmission_assignment', value === 'previous_assignee' ? undefined : value)}
        />
        {policy === 'specific_assignee' && (
          <JsonField
            label="Specific assignee (JSON)"
            value={configuration['specific_assignee']}
            onChange={(value) => set('specific_assignee', value)}
            onValidityChange={(valid) => onValidityChange(`${node.id}:specific_assignee`, valid)}
          />
        )}
      </>
    );
  }

  return <h3>{node.data.label}</h3>;
}

function EdgeFields({ edge, edgeSource, onEdgeChange, onValidityChange }: PropertiesPanelProps & { edge: Edge<EdgeData> }) {
  const transition = edge.data?.transition;
  const type = transition?.type ?? 'exclusive';
  const configuration = transition?.configuration ?? {};
  const set = (key: string, value: unknown) => onEdgeChange(type, withKey(configuration, key, value));

  const sourceConfiguration = edgeSource?.data.workflowNode.configuration ?? {};
  const outcomes = Array.isArray(sourceConfiguration['outcomes']) ? sourceConfiguration['outcomes'].map(String) : [];
  const typeOptions = TRANSITION_TYPES.some(([value]) => value === type) ? TRANSITION_TYPES : [...TRANSITION_TYPES, [type, type] as [string, string]];
  const maxIterations = configuration['max_iterations'];

  return (
    <>
      <h3>Connection</h3>
      <SelectField label="Type" value={type} options={typeOptions} onChange={(value) => onEdgeChange(value as TransitionType, configuration)} />
      {edgeSource?.data.workflowNode.type === 'core.human_task' && (
        <SelectField
          label="Outcome"
          value={typeof configuration['outcome'] === 'string' ? configuration['outcome'] : ''}
          options={[['', '(none)'], ...outcomes.map((outcome): [string, string] => [outcome, outcome])]}
          onChange={(value) => set('outcome', value)}
        />
      )}
      <JsonField
        label="Condition (JSON)"
        value={configuration['condition']}
        onChange={(value) => set('condition', value)}
        onValidityChange={(valid) => onValidityChange(`${edge.id}:condition`, valid)}
      />
      <TextField
        label="Loop limit (for a connection back to an earlier step)"
        type="number"
        value={maxIterations}
        onChange={(value) => set('max_iterations', value === '' ? undefined : Number(value))}
      />
    </>
  );
}
