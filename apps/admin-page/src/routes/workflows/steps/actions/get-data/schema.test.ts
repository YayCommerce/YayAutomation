import * as v from 'valibot';
import { describe, expect, it } from 'vitest';

import { getCouponsStep, getCustomersStep, getOrdersStep, getProductsStep } from '.';
import { messages } from '../../../model/messages';
import { defaults, normalize, schema } from './schema';

const rule = (over: Record<string, unknown>) => ({ field: '', operator: '', value: '', valueType: 'value', ...over });
const issue = (config: Record<string, unknown>) => v.safeParse(schema, normalize(config)).issues?.[0]?.message ?? null;

describe('a Get data step’s settings', () => {
  it('may have no filter at all', () => {
    expect(issue(defaults())).toBeNull();
  });

  it('drop the blank rows a form leaves, and a group left with none', () => {
    const config = normalize({
      match: 'any',
      rules: [
        rule({}),
        rule({ field: 'order.total', operator: 'greater_than', value: '5' }),
        { match: 'all', rules: [rule({})] },
      ],
    });
    expect(config.rules).toEqual([rule({ field: 'order.total', operator: 'greater_than', value: '5' })]);
    expect(config.match).toBe('any');
    expect(config.sort).toBe('desc');
  });

  it('take a field the store can read in a query', () => {
    expect(issue({ rules: [rule({ field: 'order.total', operator: 'greater_than', value: '5' })] })).toBeNull();
  });

  it('refuse a field no query reads, as the server does', () => {
    expect(issue({ rules: [rule({ field: 'order.items_count', operator: 'greater_than', value: '1' })] })).toBe(
      messages.queryField,
    );
  });

  it('keep the order the list is read in', () => {
    expect(normalize({ sort: 'asc' }).sort).toBe('asc');
    expect(normalize({ sort: 'sideways' }).sort).toBe('desc');
  });

  it('are defined for each of the four lists', () => {
    expect(
      [getOrdersStep, getCustomersStep, getProductsStep, getCouponsStep].map((step) => [
        step.id,
        step.container,
        step.kind,
      ]),
    ).toEqual([
      ['get_orders', false, 'action'],
      ['get_customers', false, 'action'],
      ['get_products', false, 'action'],
      ['get_coupons', false, 'action'],
    ]);
  });
});

describe('what the four steps hand on', () => {
  it('is a count, and a list no merge tag or rule can read', () => {
    const outputs = getOrdersStep.outputs(getOrdersStep.defaults());
    expect(outputs.map((output) => output.key)).toEqual(['count', 'total', 'orders']);
    expect(outputs.find((output) => output.key === 'orders')?.list).toBe(true);
    expect(getCustomersStep.outputs({}).map((output) => output.key)).toEqual(['count', 'customers']);
  });
});
