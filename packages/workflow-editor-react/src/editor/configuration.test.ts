import { describe, expect, it } from 'vitest';
import { withKey } from './configuration';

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
