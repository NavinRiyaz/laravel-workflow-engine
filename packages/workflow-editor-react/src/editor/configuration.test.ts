import { describe, expect, it } from 'vitest';
import type { WorkflowNode, WorkflowTransition } from '../types';
import { unusedOutcome, withKey } from './configuration';

describe('withKey', () => {
  it('sets a value without changing the original configuration', () => {
    const original = { outcome: 'approved' };

    expect(withKey(original, 'max_iterations', 3)).toEqual({ outcome: 'approved', max_iterations: 3 });
    expect(original).toEqual({ outcome: 'approved' });
  });

  it('removes a key for an empty value', () => {
    const configuration = { action: 'a', outcomes: ['x'], condition: {} };

    expect(withKey(configuration, 'action', '')).not.toHaveProperty('action');
    expect(withKey(configuration, 'outcomes', [])).not.toHaveProperty('outcomes');
    expect(withKey(configuration, 'condition', undefined)).not.toHaveProperty('condition');
  });
});

describe('unusedOutcome', () => {
  const task: WorkflowNode = { id: 'review', type: 'core.human_task', configuration: { outcomes: ['approved', 'rejected'] } };
  const connection = (source: string, outcome?: string): WorkflowTransition => ({
    id: `t-${source}-${outcome ?? 'none'}`,
    source,
    target: 'end',
    type: 'exclusive',
    configuration: outcome === undefined ? {} : { outcome },
  });

  it('picks the first outcome no connection from the task uses yet', () => {
    expect(unusedOutcome(task, [])).toBe('approved');
    expect(unusedOutcome(task, [connection('review', 'approved')])).toBe('rejected');
    expect(unusedOutcome(task, [connection('other', 'approved')])).toBe('approved');
  });

  it('picks nothing when every outcome is used', () => {
    expect(unusedOutcome(task, [connection('review', 'approved'), connection('review', 'rejected')])).toBeUndefined();
  });

  it('picks nothing for other nodes or a task without outcomes', () => {
    expect(unusedOutcome({ id: 'notify', type: 'core.action', configuration: { outcomes: ['x'] } }, [])).toBeUndefined();
    expect(unusedOutcome({ id: 'review', type: 'core.human_task', configuration: {} }, [])).toBeUndefined();
    expect(unusedOutcome(undefined, [])).toBeUndefined();
  });
});
