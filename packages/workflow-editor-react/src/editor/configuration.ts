import type { Configuration, WorkflowNode, WorkflowTransition } from '../types';

/** Set a configuration key, or remove it when the value is empty. */
export function withKey(configuration: Configuration, key: string, value: unknown): Configuration {
  const next = { ...configuration };

  if (value === undefined || value === '' || (Array.isArray(value) && value.length === 0)) {
    delete next[key];
  } else {
    next[key] = value;
  }

  return next;
}

/**
 * The first outcome of a human task that none of its connections uses yet,
 * so a new connection out of the task starts with one. The backend still
 * checks that every outcome has exactly one connection.
 */
export function unusedOutcome(source: WorkflowNode | undefined, transitions: WorkflowTransition[]): string | undefined {
  if (source?.type !== 'core.human_task' || !Array.isArray(source.configuration['outcomes'])) {
    return undefined;
  }

  const used = new Set(transitions.filter((transition) => transition.source === source.id).map((transition) => transition.configuration['outcome']));

  return source.configuration['outcomes'].map(String).find((outcome) => !used.has(outcome));
}
