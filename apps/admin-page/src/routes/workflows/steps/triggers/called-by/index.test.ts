import { describe, expect, it } from 'vitest';

import { calledByStep } from '.';

const input = (patch: Record<string, unknown>) => ({
  key: 'qty',
  label: 'Qty',
  type: 'number',
  required: true,
  default: '',
  ...patch,
});
const error = (...inputs: Record<string, unknown>[]) => calledByStep.firstError({ inputs });

describe('called by workflow', () => {
  it('makes a missing key from the label, as PHP sanitize() does', () => {
    const { inputs } = calledByStep.normalize({
      inputs: [{ label: 'Đơn hàng' }, { label: 'Email', type: 'weird' }, { key: 'x', label: 'X' }],
    }) as { inputs: { key: string; type: string }[] };

    expect(inputs.map((each) => each.key)).toEqual(['don_hang', 'email_1', 'x']);
    expect(inputs[1].type).toBe('text');
  });

  it('gives its inputs as trigger facts', () => {
    expect(calledByStep.facts({ inputs: [input({}), input({ key: 'ok', label: 'Ok', type: 'boolean' })] })).toEqual([
      { key: 'trigger.qty', label: 'Qty', type: 'number', valueType: 'number', conditional: true },
      { key: 'trigger.ok', label: 'Ok', type: 'boolean', valueType: 'boolean', conditional: true },
    ]);
  });

  it('refuses what PHP validate() refuses', () => {
    expect(error(input({}))).toBeNull();
    expect(error(input({ label: '' }))).toBe('Give every input a name.');
    expect(error(input({}), input({}))).toBe('The input “Qty” has a key that can’t be used.');
    expect(error(input({ key: 'order_id' }))).toBe('The input “Qty” has a key that can’t be used.');
    expect(error(input({ default: '1e999' }))).toBe('The default of “Qty” doesn’t fit its type.');
    expect(error(input({ default: 'many' }))).toBe('The default of “Qty” doesn’t fit its type.');
    expect(error(...Array.from({ length: 11 }, (_, i) => input({ key: `k${i}` })))).toBe('Declare at most 10 inputs.');
  });
});
