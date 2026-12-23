import type { Edge, Node } from '@xyflow/react';
import type { EdgeData, NodeData } from '../canvas/toFlow';
import type { Configuration, RoleOption, TransitionType } from '../types';
import { AssigneeFields, TargetFields, targetsOf } from './AssigneeFields';
import { withKey } from './configuration';
import { CheckboxField, JsonField, ListField, SelectField, TextField } from './fields';

interface PropertiesPanelProps {
  node: Node<NodeData> | undefined;
  edge: Edge<EdgeData> | undefined;
  /** The source node of the selected connection, for its outcomes. */
  edgeSource: Node<NodeData> | undefined;
  readOnly: boolean;
  /** Every human task of the version, for separation of duties. */
  humanTasks: Array<{ id: string; title: string }>;
  /** The host's roles, or null when it keeps no roles table (ADR-088). */
  roles: RoleOption[] | null;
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

const APPROVAL_STRATEGIES: Array<[string, string]> = [
  ['any', 'Any one assignee'],
  ['all', 'Every assignee'],
  ['threshold', 'A number of assignees'],
];

const JOIN_POLICIES: Array<[string, string]> = [
  ['all', 'All branches'],
  ['any', 'Any one branch'],
  ['threshold', 'A number of branches'],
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

function NodeFields({ node, humanTasks, roles, onNodeChange }: PropertiesPanelProps & { node: Node<NodeData> }) {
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
    const approval = approvalOf(configuration);
    const multiApproval = approval.strategy !== 'any';
    const outcomes = Array.isArray(configuration['outcomes']) ? configuration['outcomes'].map(String) : [];

    // A multi-approval task is always resubmitted to all its assignees, so
    // the resubmission settings are dropped when one is chosen (ADR-081).
    const setApproval = (next: Approval) => {
      let changed = withKey(configuration, 'approval', next.strategy === 'any' ? undefined : next);

      if (next.strategy !== 'any') {
        changed = withKey(withKey(changed, 'resubmission_assignment', undefined), 'specific_assignee', undefined);
      }

      onNodeChange(changed);
    };

    return (
      <>
        <h3>Human task</h3>
        <TextField label="Title" value={configuration['title']} onChange={(value) => set('title', value)} />
        <DeadlineFields value={configuration['deadline']} onChange={(deadline) => set('deadline', deadline)} />
        <ListField label="Outcomes (comma-separated)" value={configuration['outcomes']} onChange={(value) => set('outcomes', value)} />
        <AssigneeFields value={configuration['assignees']} roles={roles} onChange={(targets) => set('assignees', targets)} />
        <SelectField
          label="Who must approve"
          value={approval.strategy}
          options={APPROVAL_STRATEGIES}
          onChange={(strategy) =>
            setApproval(strategy === 'any' ? { strategy } : { ...approval, strategy, outcome: approval.outcome ?? outcomes[0] ?? '' })
          }
        />
        {multiApproval && (
          <SelectField
            label="Approval outcome"
            value={approval.outcome ?? ''}
            options={[['', '(choose)'], ...outcomes.map((outcome): [string, string] => [outcome, outcome])]}
            onChange={(outcome) => setApproval({ ...approval, outcome })}
          />
        )}
        {approval.strategy === 'threshold' && (
          <TextField
            label="Approvals needed"
            type="number"
            value={approval.count}
            onChange={(value) => {
              const { count: _previous, ...rest } = approval;
              setApproval(value === '' ? rest : { ...rest, count: Number(value) });
            }}
          />
        )}
        {multiApproval ? (
          <p className="wfe-hint">After resubmission, every assignee votes again.</p>
        ) : (
          <SelectField
            label="After resubmission, assign to"
            value={policy}
            options={RESUBMISSION_OPTIONS}
            onChange={(value) => set('resubmission_assignment', value === 'previous_assignee' ? undefined : value)}
          />
        )}
        {!multiApproval && policy === 'specific_assignee' && (
          <TargetFields
            label="Specific assignee"
            target={targetsOf([configuration['specific_assignee']])[0] ?? { type: roles === null ? 'user' : 'role', id: '' }}
            roles={roles}
            onChange={(target) => set('specific_assignee', target)}
          />
        )}
        <SeparationFields
          rules={separationOf(configuration)}
          otherTasks={humanTasks.filter((task) => task.id !== node.id)}
          onChange={(rules) => set('separation_of_duties', rules)}
        />
      </>
    );
  }

  if (type === 'core.join') {
    const policy = typeof configuration['policy'] === 'string' ? configuration['policy'] : 'all';

    return (
      <>
        <h3>Join</h3>
        <SelectField
          label="Continue after"
          value={policy}
          options={JOIN_POLICIES}
          onChange={(value) =>
            onNodeChange(value === 'threshold' ? { policy: value, count: 2 } : value === 'all' ? {} : { policy: value })
          }
        />
        {policy === 'threshold' && (
          <TextField
            label="Number of branches"
            type="number"
            value={configuration['count']}
            onChange={(value) => set('count', value === '' ? undefined : Number(value))}
          />
        )}
        <p className="wfe-hint">The branches still open are cancelled when the join continues.</p>
      </>
    );
  }

  if (type === 'core.decision') {
    return (
      <>
        <h3>Decision</h3>
        <p className="wfe-hint">
          Follows the first connection whose condition matches. Give each other connection a condition, and make exactly one
          connection the fallback for when none matches.
        </p>
      </>
    );
  }

  if (type === 'core.parallel') {
    return (
      <>
        <h3>Parallel split</h3>
        <p className="wfe-hint">Starts every connected branch at once. All branches must meet at one join.</p>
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

  if (type === 'parallel') {
    return (
      <>
        <h3>Parallel branch</h3>
        <p className="wfe-hint">A branch of a parallel split; it has no conditions.</p>
      </>
    );
  }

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

interface Separation {
  exclude_starter?: boolean;
  exclude_deciders_of?: string[];
}

/** Who must not decide the task (ADR-083); the key is removed when nobody is excluded. */
function SeparationFields({
  rules,
  otherTasks,
  onChange,
}: {
  rules: Separation;
  otherTasks: Array<{ id: string; title: string }>;
  onChange: (rules: Separation | undefined) => void;
}) {
  const deciders = rules.exclude_deciders_of ?? [];

  function change(excludeStarter: boolean, decidersOf: string[]): void {
    const next: Separation = {
      ...(excludeStarter ? { exclude_starter: true } : {}),
      ...(decidersOf.length > 0 ? { exclude_deciders_of: decidersOf } : {}),
    };

    onChange(Object.keys(next).length === 0 ? undefined : next);
  }

  return (
    <div className="wfe-field">
      <span>Who must not decide</span>
      <CheckboxField
        label="The person who started the workflow"
        checked={rules.exclude_starter === true}
        onChange={(checked) => change(checked, deciders)}
      />
      {otherTasks.map((task) => (
        <CheckboxField
          key={task.id}
          label={`Whoever decided: ${task.title}`}
          checked={deciders.includes(task.id)}
          onChange={(checked) => change(rules.exclude_starter === true, checked ? [...deciders, task.id] : deciders.filter((id) => id !== task.id))}
        />
      ))}
    </div>
  );
}

function separationOf(configuration: Configuration): Separation {
  const rules = configuration['separation_of_duties'];

  if (typeof rules !== 'object' || rules === null || Array.isArray(rules)) {
    return {};
  }

  const { exclude_starter: excludeStarter, exclude_deciders_of: decidersOf } = rules as Record<string, unknown>;

  return {
    ...(excludeStarter === true ? { exclude_starter: true } : {}),
    ...(Array.isArray(decidersOf) ? { exclude_deciders_of: decidersOf.filter((id): id is string => typeof id === 'string') } : {}),
  };
}

interface Approval {
  strategy: string;
  outcome?: string;
  count?: number;
}

function approvalOf(configuration: Configuration): Approval {
  const approval = configuration['approval'];

  if (typeof approval !== 'object' || approval === null || Array.isArray(approval)) {
    return { strategy: 'any' };
  }

  const { strategy, outcome, count } = approval as Record<string, unknown>;

  return {
    strategy: typeof strategy === 'string' ? strategy : 'any',
    ...(typeof outcome === 'string' ? { outcome } : {}),
    ...(typeof count === 'number' ? { count } : {}),
  };
}

interface Deadline {
  due?: string;
  remind?: string;
}

/** When the task is due and when to remind (ADR-086); the key is removed when both are empty. */
function DeadlineFields({ value, onChange }: { value: unknown; onChange: (deadline: Deadline | undefined) => void }) {
  const deadline: Deadline = typeof value === 'object' && value !== null ? (value as Deadline) : {};
  const change = (key: keyof Deadline, text: string) => {
    const next = withKey(deadline as Configuration, key, text.trim()) as Deadline;

    onChange(Object.keys(next).length === 0 ? undefined : next);
  };

  return (
    <>
      <TextField label="Due after (e.g. P3D or PT4H)" value={deadline.due} onChange={(text) => change('due', text)} />
      <TextField label="Remind after (e.g. P2D)" value={deadline.remind} onChange={(text) => change('remind', text)} />
    </>
  );
}
