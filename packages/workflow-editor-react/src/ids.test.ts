import { describe, expect, it } from 'vitest';
import { uuidv7 } from './ids';

describe('uuidv7', () => {
  it('creates a version 7 UUID with the RFC 9562 variant', () => {
    expect(uuidv7()).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
  });

  it('starts with the millisecond timestamp, so IDs sort by creation time', () => {
    const id = uuidv7(0x0190_1234_5678);

    expect(id.startsWith('01901234-5678-7')).toBe(true);
    expect(uuidv7(1_000) < uuidv7(2_000)).toBe(true);
  });

  it('creates different IDs within the same millisecond', () => {
    expect(uuidv7(1_000)).not.toBe(uuidv7(1_000));
  });
});
