import * as v from 'valibot';
import { describe, expect, it } from 'vitest';

import { getCouponsStep, getCustomersStep, getOrdersStep, getProductsStep } from '.';
import { plainSummary } from '../..';
import { messages } from '../../../model/messages';
import { fieldSource } from '../../core/data';
import { defaults, normalize, schemaFor } from './schema';

const rule = (over: Record<string, unknown>) => ({ field: '', operator: '', value: '', valueType: 'value', ...over });
const issue = (config: Record<string, unknown>, item = 'order') =>
  v.safeParse(schemaFor(item), normalize(config)).issues?.[0]?.message ?? null;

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

describe('filters on a product or a coupon', () => {
  const price = rule({ field: 'product.price', operator: 'greater_than', value: '10' });
  const amount = rule({ field: 'coupon.amount', operator: 'greater_than', value: '10' });

  it('pass the schema of their own step', () => {
    expect(issue({ rules: [price] }, 'product')).toBeNull();
    expect(issue({ rules: [amount] }, 'coupon')).toBeNull();
  });

  it('still fail on a field of another entity, or an unknown one', () => {
    expect(issue({ rules: [amount] }, 'product')).toBe(messages.queryField);
    expect(issue({ rules: [rule({ field: 'product.nope', operator: 'is', value: 'x' })] }, 'product')).toBe(
      messages.queryField,
    );
    expect(issue({ rules: [price] }, 'order')).toBe(messages.queryField);
  });

  it('name the field on the card', () => {
    const card = (step: typeof getProductsStep, rules: unknown[]) =>
      plainSummary(step.summary(step.normalize({ rules }), fieldSource(null)));
    expect(card(getProductsStep, [price])).toBe('Product price is greater than $10');
    expect(card(getCouponsStep, [amount])).toBe('Coupon amount is greater than 10');
    expect(card(getProductsStep, [])).toBe('All products');
  });

  it('are offered to a Condition only for a data item: a coupon is read only through a list', () => {
    expect(fieldSource('order_created').field('coupon.amount')).toBeUndefined();
    expect(fieldSource('product_low_stock').field('product.price')?.label).toBe('Product price');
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
