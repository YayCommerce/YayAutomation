import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { criteriaFeatures } from '@edition/criteria';
import type { StepId, WorkflowGraph } from '@yaymatik/types';
import { describe, expect, it } from 'vitest';
import { sprintf } from '@wordpress/i18n';

import { factsOf, loopItemOf, outputsOf } from '..';
import { messages } from '../../model/messages';
import { inputKey } from '../triggers/called-by/schema';
import { fieldByPath, tagError } from './data';
import { availableVariables, groupVariables, ruleOnlyVariables } from './variables';

/** Shared with PHP `ValidatorTest::test_variables_a_step_can_use`. */
const { cases, inputKeys } = JSON.parse(
  readFileSync(resolve(__dirname, '../../../../../../../tests/fixtures/variables.json'), 'utf8'),
) as {
  cases: { name: string; graph: WorkflowGraph; nodeId: string; keys: string[] }[];
  inputKeys: { name: string; labels: string[]; keys: string[] }[];
};

/** The keys this edition has: the free one has none of Pro's data fields. */
const inEdition = (keys: string[]) =>
  keys.filter(
    (key) => key.startsWith('steps.') || key.startsWith('loop.') || key.startsWith('trigger.') || fieldByPath(key),
  );

describe('availableVariables', () => {
  it.each(cases.map((c) => [c.name, c] as const))('%s', (_name, { graph, nodeId, keys }) => {
    expect(availableVariables(graph, nodeId, outputsOf, loopItemOf, factsOf).map((variable) => variable.key)).toEqual(
      inEdition(keys),
    );
  });

  // Shared with PHP `CalledByTest::key_cases()`.
  it.each(inputKeys.map((c) => [c.name, c] as const))('input keys: %s', (_name, { labels, keys }) => {
    const made: string[] = [];
    for (const label of labels) made.push(inputKey(label, made));
    expect(made).toEqual(keys);
  });

  it('carries label and type', () => {
    const { graph } = cases.find((c) => c.nodeId === 'status')!;
    const variables = availableVariables(graph, 'status', outputsOf, loopItemOf, factsOf);
    expect(variables).toContainEqual({
      key: 'order.total',
      label: 'Order total',
      type: 'money',
      block: false,
    });
    expect(variables).toContainEqual({
      key: 'steps.c.result',
      label: 'Result',
      type: 'enum',
      block: false,
    });
  });

  it.each([
    ['money', 'money'],
    ['number', 'number'],
    ['text', 'string'],
  ])('lists a Set variable %s value by its name, as type %s', (type, expected) => {
    const { graph } = cases.find((c) => c.nodeId === 'note' && c.graph.nodes.some((n) => n.id === 'sv'))!;
    const withType = {
      ...graph,
      nodes: graph.nodes.map((n) =>
        n.id === 'sv' ? { ...n, data: { ...n.data, config: { ...n.data.config, type } } } : n,
      ),
    };
    expect(availableVariables(withType, 'note', outputsOf, loopItemOf, factsOf).at(-1)).toEqual({
      key: 'steps.sv.value',
      label: 'Bonus',
      type: expected,
      block: false,
    });
    expect(
      availableVariables(withType, 'sv', outputsOf, loopItemOf, factsOf).map((variable) => variable.key),
    ).not.toContain('steps.sv.value');
  });

  it('flags block data fields and block outputs, e.g. the product grids and the coupon box of a Generate coupon above', () => {
    const node = (id: string, kind: 'trigger' | 'action', block: StepId) => ({
      id,
      kind,
      position: { x: 0, y: 0 },
      data: { block, config: {} },
    });
    const graph: WorkflowGraph = {
      nodes: [
        node('t', 'trigger', 'order_created'),
        node('c', 'action', 'generate_coupon'),
        node('m', 'action', 'send_email'),
      ],
      edges: [
        { id: 't-c', source: 't', target: 'c' },
        { id: 'c-m', source: 'c', target: 'm' },
      ],
    };
    const variables = availableVariables(graph, 'm', outputsOf, loopItemOf, factsOf);
    expect(variables.filter((variable) => variable.block).map((variable) => variable.key)).toEqual(
      inEdition([
        'order.payment_button',
        'order.cross_sell_products',
        'order.upsell_products',
        'order.review_products',
        'site.welcome_links',
        'site.shop_button',
        'site.account_button',
        'site.reset_password_button',
        'site.new_products',
        'steps.c.box',
      ]),
    );
    expect(variables.find((variable) => variable.key === 'steps.c.code')?.block).toBe(false);
    expect(variables.find((variable) => variable.key === 'order.has_products_not_reviewed')?.block).toBe(false);
  });
});

describe('custom fields', () => {
  it('are not offered by Insert variable, and are not a known tag', () => {
    const keys = availableVariables(
      {
        nodes: [
          {
            id: 't',
            kind: 'trigger',
            position: { x: 0, y: 0 },
            data: { block: 'order_created', config: {} },
          },
        ],
        edges: [],
      },
      't',
      outputsOf,
      loopItemOf,
      factsOf,
    ).map((variable) => variable.key);
    expect(keys).not.toContain('order.meta');
    expect(keys).not.toContain('customer.meta');
    expect(keys).toContain('order.total');
    expect(tagError(['{{ order.meta }}'])).toBe(sprintf(messages.unknownVariable, '{{ order.meta }}'));
  });
});

// Custom field rules come with Pro's data.
describe.runIf(criteriaFeatures.groups)('ruleOnlyVariables', () => {
  const variable = (key: string) => ({ key, label: key, type: 'string', block: false });

  it('offers the custom fields of the items a step has, for rules', () => {
    const keys = ruleOnlyVariables([variable('order.total'), variable('customer.email')]).map((v) => v.key);
    expect(keys).toEqual(['order.meta', 'customer.last_added_to_cart', 'customer.segments', 'customer.meta']);
  });

  it('none for an item the step does not have', () => {
    expect(ruleOnlyVariables([variable('customer.email')]).map((v) => v.key)).toEqual([
      'customer.last_added_to_cart',
      'customer.segments',
      'customer.meta',
    ]);
    expect(ruleOnlyVariables([variable('site.name')])).toEqual([]);
  });
});

describe('groupVariables', () => {
  it('groups by data item, relations as labelled sections, then one group per step above', () => {
    const { graph } = cases.find((c) => c.nodeId === 'status')!;
    const groups = groupVariables(availableVariables(graph, 'status', outputsOf, loopItemOf, factsOf));
    const order = groups.find((g) => g.id === 'order')!;

    expect(order.source).toBe('data');
    expect(order.sections.map((s) => [s.path, s.label])).toEqual([
      ['order', null],
      ['order.customer', 'Customer'],
    ]);
    expect(order.sections[1].variables[0].key).toMatch(/^order\.customer\./);
    expect(groups.find((g) => g.id === 'c')).toEqual({
      id: 'c',
      source: 'step',
      sections: [{ path: 'steps.c', label: null, variables: [expect.objectContaining({ key: 'steps.c.result' })] }],
    });
    // Data first, steps after.
    expect(groups.findIndex((g) => g.source === 'step')).toBeGreaterThan(groups.findIndex((g) => g.id === 'site'));
  });
});
