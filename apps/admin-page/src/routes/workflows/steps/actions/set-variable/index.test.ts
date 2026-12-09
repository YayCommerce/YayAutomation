import { describe, expect, it } from 'vitest';

import { setVariableStep } from '.';

const error = (config: Record<string, unknown>) =>
  setVariableStep.firstError({ name: 'Bonus', type: 'number', value: '1', ...config });

describe('set variable', () => {
  it('takes a number or one variable for a number or money, as PHP validate() does', () => {
    expect(error({ value: '12.5' })).toBeNull();
    expect(error({ type: 'money', value: '{{ order.total }}' })).toBeNull();
    expect(error({ value: '{{ order.total | money }}' })).toBe('Enter a number or one variable.');
    expect(error({ value: 'Total {{ order.total }}' })).toBe('Enter a number or one variable.');
    expect(error({ value: '12,5' })).toBe('Enter a number or one variable.');
    expect(error({ type: 'text', value: 'Total {{ order.total }}' })).toBeNull();
  });

  it('limits the name', () => {
    expect(error({ name: 'x'.repeat(41) })).toBe('Use at most 40 characters for the name.');
  });

  it('names its value after the variable', () => {
    expect(setVariableStep.outputs({ name: ' Bonus ', type: 'money', value: '1' })).toEqual([
      { key: 'value', label: 'Bonus', type: 'money' },
    ]);
    expect(setVariableStep.outputs({ name: '', type: 'text', value: '' })[0].label).toBe('Value');
  });
});
