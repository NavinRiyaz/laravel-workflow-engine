import { describe, expect, it } from 'vitest';
import { suggestKey } from './suggestKey';

describe('suggestKey', () => {
  it.each([
    ['Licence application', 'licence_application'],
    ['  Building permit (2026)  ', 'building_permit_2026'],
    ['2026 Renewals', 'renewals'],
    ['Café opening', 'cafe_opening'],
    ['!!!', ''],
  ])('turns "%s" into "%s"', (name, key) => {
    expect(suggestKey(name)).toBe(key);
  });

  it('keeps keys within 100 characters', () => {
    expect(suggestKey('a'.repeat(150))).toHaveLength(100);
  });
});
