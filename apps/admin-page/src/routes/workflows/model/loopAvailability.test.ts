import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import type { WorkflowGraph } from '@yaymatik/types';
import { describe, expect, it } from 'vitest';
import { sprintf } from '@wordpress/i18n';

import { factsOf, loopItemOf, outputsOf } from '../steps';
import { loopNote, loopProvides, missingDataText } from '../steps/core/data';
import { availableVariables } from '../steps/core/variables';
import { messages } from './messages';
import { availableData, validateWorkflow } from './validation';

interface Case {
  name: string;
  graph: WorkflowGraph;
  expect: Record<string, { code: string; message: keyof typeof messages; args: string[] }[]>;
  variables?: Record<string, { has?: string[]; hasNot?: string[] }>;
}

/** Shared with PHP `LoopActionsValidationTest::test_shared_cases`. */
const { cases } = JSON.parse(
  readFileSync(resolve(__dirname, '../../../../../../tests/fixtures/loop-availability.json'), 'utf8'),
) as { cases: Case[] };

describe('what a loop gives its body', () => {
  it.each(cases.map((c) => [c.name, c] as const))('%s', (_name, { graph, expect: expected, variables }) => {
    const issues = validateWorkflow({ name: 'Loop', graph });
    for (const [id, want] of Object.entries(expected)) {
      const found = issues.filter((issue) => issue.nodeId === id).map((issue) => [issue.code, issue.message]);
      expect(found, id).toEqual(
        want.map((issue) => [issue.code, sprintf(messages[issue.message], ...(issue.args as [string, string]))]),
      );
    }
    for (const [id, keys] of Object.entries(variables ?? {})) {
      const listed = availableVariables(graph, id, outputsOf, loopItemOf, factsOf).map((variable) => variable.key);
      for (const key of keys.has ?? []) expect(listed, `${id} has ${key}`).toContain(key);
      for (const key of keys.hasNot ?? []) expect(listed, `${id} has no ${key}`).not.toContain(key);
    }
  });

  it('offers a loop its items data to the steps inside it only', () => {
    const { graph } = cases[0]!;
    const at = availableData(graph)!;
    expect(at('n')).toEqual(expect.arrayContaining(['order', 'customer']));
    expect(at('after')).not.toContain('order');
    expect(availableData(graph, false)!('n')).not.toContain('order');
  });
});

describe('what an item gives', () => {
  it('order gives itself and its customer; customer and product themselves; the list-only ones nothing', () => {
    expect(loopProvides('order')).toEqual(['order', 'customer']);
    expect(loopProvides('customer')).toEqual(['customer']);
    expect(loopProvides('product')).toEqual(['product']);
    for (const type of ['coupon', 'order_item', 'cart_item', null]) expect(loopProvides(type)).toEqual([]);
  });

  it('says where missing data could come from, and says nothing more when no list gives it', () => {
    expect(missingDataText('order')).toBe(sprintf(messages.missingDataIn, 'Order', 'Get orders'));
    expect(missingDataText('cart')).toBe(sprintf(messages.missingData, 'Cart'));
  });

  it('names what the loop changes for its steps', () => {
    expect(loopNote('order')).toBe('Inside this loop, Order and Customer mean each item’s.');
    expect(loopNote('customer')).toBe('Inside this loop, Customer means each item’s.');
    expect(loopNote('product')).toBe('Inside this loop, Product means each item’s.');
    expect(loopNote('coupon')).toBeNull();
    expect(loopNote('order_item')).toBeNull();
  });
});
