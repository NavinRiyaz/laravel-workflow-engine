import { useId } from 'react';
import type { RoleOption } from '../types';
import { SelectField, TextField } from './fields';

export interface AssigneeTarget {
  type: string;
  id: string;
}

const TYPES: Array<[string, string]> = [
  ['user', 'User'],
  ['role', 'Role'],
];

/** Reads saved assignees, keeping only well-formed {type, id} entries. */
export function targetsOf(value: unknown): AssigneeTarget[] {
  return (Array.isArray(value) ? value : []).flatMap((item: unknown) =>
    typeof item === 'object' && item !== null && typeof (item as AssigneeTarget).type === 'string'
      ? [{ type: (item as AssigneeTarget).type, id: String((item as AssigneeTarget).id ?? '') }]
      : [],
  );
}

interface TargetFieldsProps {
  label: string;
  target: AssigneeTarget;
  /** The host's roles, or null when it keeps no roles table. */
  roles: RoleOption[] | null;
  onChange: (target: AssigneeTarget) => void;
}

/**
 * One assignee: a type, then a role chosen by name (its id is saved,
 * ADR-088) or a typed id.
 */
export function TargetFields({ label, target, roles, onChange }: TargetFieldsProps) {
  const pickRole = target.type === 'role' && roles !== null;
  // A role that is no longer in the table stays visible instead of vanishing.
  const known = roles?.some((role) => role.id === target.id) ?? false;
  const roleOptions: Array<[string, string]> = [
    ['', '(choose a role)'],
    ...(roles ?? []).map((role): [string, string] => [role.id, role.label]),
    ...(target.id !== '' && !known ? [[target.id, `Unknown role (${target.id})`] as [string, string]] : []),
  ];

  return (
    <>
      <SelectField label={`${label} type`} value={target.type} options={TYPES} onChange={(type) => onChange({ type, id: '' })} />
      {pickRole ? (
        <SelectField label={`${label} role`} value={target.id} options={roleOptions} onChange={(id) => onChange({ ...target, id })} />
      ) : (
        <TextField
          label={`${label} ${target.type === 'role' ? 'role ID' : 'user ID'}`}
          value={target.id}
          onChange={(id) => onChange({ ...target, id: id.trim() })}
        />
      )}
    </>
  );
}

interface AssigneeFieldsProps {
  value: unknown;
  roles: RoleOption[] | null;
  onChange: (targets: AssigneeTarget[]) => void;
}

/** The list of a human task's assignees, one row each. */
export function AssigneeFields({ value, roles, onChange }: AssigneeFieldsProps) {
  const headingId = useId();
  const targets = targetsOf(value);
  const replace = (index: number, target: AssigneeTarget) => onChange(targets.map((current, i) => (i === index ? target : current)));

  return (
    <div className="wfe-field" role="group" aria-labelledby={headingId}>
      <span id={headingId}>Assignees</span>
      {targets.map((target, index) => (
        <div key={index} className="wfe-assignee">
          <TargetFields label={`Assignee ${index + 1}`} target={target} roles={roles} onChange={(next) => replace(index, next)} />
          <button type="button" onClick={() => onChange(targets.filter((_, i) => i !== index))}>
            Remove assignee {index + 1}
          </button>
        </div>
      ))}
      <button type="button" onClick={() => onChange([...targets, { type: roles === null ? 'user' : 'role', id: '' }])}>
        Add assignee
      </button>
    </div>
  );
}
