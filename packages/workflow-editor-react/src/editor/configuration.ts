import type { Configuration } from '../types';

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
