import { describe, expect, it } from 'vitest';

import { switchStep } from '.';
import { normalize } from './schema';

const rule = { field: 'order.total', operator: 'greater_than', value: '100', valueType: 'value' };
const item = (id: string, label = '', rules: unknown[] = [rule]) => ({ id, label, match: 'all', rules });

describe('switch', () => {
  it('starts with one case of its own id, then Otherwise', () => {
    const [first, again] = [switchStep.defaults(), switchStep.defaults()] as { cases: { id: string }[] }[];
    expect(first.cases).toHaveLength(1);
    expect(first.cases[0].id).toMatch(/^case-/);
    expect(first.cases[0].id).not.toBe(again.cases[0].id);
    expect(switchStep.handles(first).map((handle) => handle.label)).toEqual(['Case 1', 'Otherwise']);
  });

  it('keeps ids as stored, as PHP sanitize() does', () => {
    expect(normalize({ cases: [{ ...item(' Case-A '), extra: 1 }] }).cases[0]).toEqual(item('Case-A'));
  });

  it('checks each case as PHP validate() does', () => {
    const error = (cases: unknown[]) => switchStep.firstError({ cases });
    expect(error([item('case-a')])).toBeNull();
    expect(error([])).toBe('Add a case.');
    expect(error(Array.from({ length: 11 }, (_, i) => item(`case-${i}`)))).toBe('Use at most 10 cases.');
    expect(error([item('case-a'), item('case-a')])).toBe('Each case needs its own id.');
    expect(error([item('default')])).toBe('Each case needs its own id.');
    expect(error([item('case a')])).toBe('Each case needs its own id.');
    expect(error([item('case-a', 'x'.repeat(41))])).toBe('Use at most 40 characters for a case name.');
    expect(error([item('case-a', '', [])])).not.toBeNull();
  });

  it('reads the data of every case', () => {
    const config = { cases: [item('a'), item('b', '', [{ ...rule, field: 'customer.first_name' }])] };
    expect(switchStep.uses(config)).toEqual(['order', 'customer']);
  });
});
