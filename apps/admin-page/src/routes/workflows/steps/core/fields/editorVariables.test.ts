import { describe, expect, it } from 'vitest';

import type { Variable } from '../variables';
import { editorVariableGroups } from './editorVariables';

const variable = (key: string): Variable => ({ key, label: key, type: 'string', block: false });

describe('editorVariableGroups', () => {
  it('names data items, trigger facts and steps, numbering steps that share a label', () => {
    const groups = editorVariableGroups(
      [
        'trigger.role',
        'customer.first_name',
        'order.total',
        'order.customer.email',
        'steps.c1.value',
        'steps.c2.value',
        'steps.coupon.code',
        'loop.index',
      ].map(variable),
      {
        trigger: { id: 'yaywholesale_approved', label: 'Wholesale request approved', kind: 'trigger', provides: [] },
        steps: {
          c1: { label: 'Condition', kind: 'condition', summary: '' },
          c2: { label: 'Condition', kind: 'condition', summary: '' },
          coupon: { label: 'Generate coupon', kind: 'action', summary: '' },
        },
      },
    );

    expect(groups.get('trigger.role')).toBe('Wholesale request approved');
    expect(groups.get('customer.first_name')).toBe('Customer');
    expect(groups.get('order.total')).toBe('Order');
    expect(groups.get('order.customer.email')).toBe('Order › Customer');
    expect(groups.get('steps.c1.value')).toBe('Condition 1');
    expect(groups.get('steps.c2.value')).toBe('Condition 2');
    expect(groups.get('steps.coupon.code')).toBe('Generate coupon');
    expect(groups.get('loop.index')).toBe('Loop item');
  });
});
