import type { WorkflowGraph, WorkflowNode } from '@yaymatik/types';
import { describe, expect, it } from 'vitest';

import { queryListItem } from '.';
import { factsOf, loopItemOf, outputsOf, steps } from '../..';
import { messages } from '../../../model/messages';
import { availableLists, availableVariables, fieldsAt } from '../../core/variables';

const node = (id: string, kind: WorkflowNode['kind'], block: string, config: object, parentId?: string) =>
  ({ id, kind, position: { x: 0, y: 0 }, data: { block, config }, ...(parentId ? { parentId } : {}) }) as WorkflowNode;

/** Trigger → Get orders `get` → For each `fe` over `source` → body: Add note `note`. `before: false` puts Get orders after the loop. */
const graph = (source: string, before = true): WorkflowGraph => ({
  nodes: [
    node('t', 'trigger', 'order_status_changed', {}),
    node('get', 'action', 'get_orders', { match: 'all', rules: [], sort: 'desc' }),
    node('fe', 'action', 'for_each', { source }),
    node('note', 'action', 'add_order_note', { note: 'x' }, 'fe'),
  ],
  edges: before
    ? [
        { id: 'a', source: 't', target: 'get' },
        { id: 'b', source: 'get', target: 'fe' },
        { id: 'c', source: 'fe', target: 'note', sourceHandle: 'body' },
      ]
    : [
        { id: 'a', source: 't', target: 'fe' },
        { id: 'b', source: 'fe', target: 'note', sourceHandle: 'body' },
        { id: 'c', source: 'fe', target: 'get', sourceHandle: 'done' },
      ],
});

const issue = (source: string, before = true) =>
  steps.for_each.firstIssue({ source }, fieldsAt(graph(source, before), 'fe', outputsOf, loopItemOf, factsOf));

describe('For each over a Get data list', () => {
  it('names the entity of the list from its key', () => {
    expect(['orders', 'customers', 'products', 'coupons'].map((key) => queryListItem(`steps.x.${key}`))).toEqual([
      'order',
      'customer',
      'product',
      'coupon',
    ]);
    expect(queryListItem('steps.x.count')).toBeNull();
    expect(queryListItem('order.items')).toBeNull();
  });

  it('takes a list from a step above it, and loops over that entity', () => {
    expect(issue('steps.get.orders')).toBeNull();
    expect(steps.for_each.loopItem({ source: 'steps.get.orders' })).toBe('order');
    expect(steps.for_each.uses({ source: 'steps.get.orders' })).toEqual([]);
  });

  it('refuses one from a step that is not above it, or that is not there', () => {
    expect(issue('steps.get.orders', false)?.message).toBe(messages.forEachList);
    expect(issue('steps.nope.orders')?.message).toBe(messages.forEachList);
  });

  it('keeps its fixed lists as before', () => {
    expect(issue('order.items')).toBeNull();
    expect(steps.for_each.loopItem({ source: 'order.items' })).toBe('order_item');
    expect(steps.for_each.firstIssue({ source: '' })).not.toBeNull();
  });

  it('lists the lists above it, not the ones a step below gives', () => {
    expect(availableLists(graph('steps.get.orders'), 'fe', outputsOf).map((list) => list.path)).toEqual([
      'steps.get.orders',
    ]);
    expect(availableLists(graph('steps.get.orders', false), 'fe', outputsOf)).toEqual([]);
  });

  it('keeps the list out of the variables a step can insert, but not the count', () => {
    const keys = availableVariables(graph('steps.get.orders'), 'note', outputsOf, loopItemOf, factsOf).map(
      (variable) => variable.key,
    );
    expect(keys).toContain('steps.get.count');
    expect(keys).toContain('steps.get.total');
    expect(keys).not.toContain('steps.get.orders');
  });

  it('shows the list by what it holds on the card', () => {
    expect(
      steps.for_each.summary(
        { source: 'steps.get.orders' },
        fieldsAt(graph('steps.get.orders'), 'fe', outputsOf, loopItemOf, factsOf),
      ),
    ).toContain('Orders');
  });
});
