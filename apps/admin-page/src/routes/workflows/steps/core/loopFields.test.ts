import type { WorkflowGraph, WorkflowNode } from '@yaymatik/types';
import { describe, expect, it } from 'vitest';
import { sprintf } from '@wordpress/i18n';

import { factsOf, loopItemOf, outputsOf, plainSummary, steps } from '..';
import { messages } from '../../model/messages';
import { validateWorkflow } from '../../model/validation';
import { availableVariables, fieldsAt } from './variables';

/** Mirrors PHP `LoopFieldsTest`: trigger → For each (order items) → body: Set variable `sv` → condition `c`; after: condition `after`. */
function loopGraph(rule: Record<string, unknown>, where: 'c' | 'after' = 'c', type = 'number'): WorkflowGraph {
  const rules = (r: Record<string, unknown>) => ({ match: 'all', rules: [{ valueType: 'value', ...r }] });
  const any = rules({ field: 'order.total', operator: 'greater_than', value: '0' });
  const node = (id: string, kind: WorkflowNode['kind'], block: string, config: object, parentId?: string) =>
    ({
      id,
      kind,
      position: { x: 0, y: 0 },
      data: { block, config },
      ...(parentId ? { parentId } : {}),
    }) as WorkflowNode;
  return {
    nodes: [
      node('t', 'trigger', 'order_status_changed', {}),
      node('fe', 'action', 'for_each', { source: 'order.items' }),
      node(
        'sv',
        'action',
        'set_variable',
        { name: 'Amount', type, value: type === 'text' ? '{{ loop.item.name }}' : '{{ loop.item.quantity }}' },
        'fe',
      ),
      node('c', 'condition', 'condition', where === 'c' ? rules(rule) : any, 'fe'),
      node('after', 'condition', 'condition', where === 'after' ? rules(rule) : any),
      node('note', 'action', 'add_order_note', { note: 'Done' }),
    ],
    edges: [
      { id: 't-fe', source: 't', target: 'fe' },
      { id: 'fe-sv', source: 'fe', target: 'sv', sourceHandle: 'body' },
      { id: 'sv-c', source: 'sv', target: 'c' },
      { id: 'fe-after', source: 'fe', target: 'after', sourceHandle: 'done' },
      { id: 'after-note', source: 'after', target: 'note', sourceHandle: 'then' },
    ],
  };
}

const issue = (rule: Record<string, unknown>, where: 'c' | 'after' = 'c', type = 'number') =>
  validateWorkflow({ name: 'Loop', graph: loopGraph(rule, where, type) }).find((i) => i.nodeId === where)?.message ??
  null;

const rule = (field: string, operator: string, value: string) => ({ field, operator, value });

describe('rules in a For each', () => {
  it('on the loop item and its number are valid in the body', () => {
    expect(issue(rule('loop.item.quantity', 'greater_than', '1'))).toBeNull();
    expect(issue(rule('loop.index', 'equal', '2'))).toBeNull();
    expect(issue(rule('loop.item.name', 'contains', 'Hat'))).toBeNull();
  });

  it('on a body step’s value, by its type', () => {
    expect(issue(rule('steps.sv.value', 'greater_than', '1'), 'c', 'number')).toBeNull();
    expect(issue(rule('steps.sv.value', 'greater_than', '9.5'), 'c', 'money')).toBeNull();
    expect(issue(rule('steps.sv.value', 'contains', 'Hat'), 'c', 'text')).toBeNull();
    expect(issue(rule('steps.sv.value', 'contains', 'Hat'), 'c', 'number')).toBe(messages.ruleComparison);
    expect(issue(rule('steps.sv.value', 'greater_than', 'many'), 'c', 'money')).toBe(messages.ruleNumber);
  });

  it('after the loop: a body step’s value and the count, not the item', () => {
    expect(issue(rule('steps.sv.value', 'greater_than', '1'), 'after')).toBeNull();
    expect(issue(rule('steps.fe.count', 'greater_than', '1'), 'after')).toBeNull();
    expect(issue(rule('loop.item.quantity', 'greater_than', '1'), 'after')).toBe(messages.ruleVariable);
    expect(issue(rule('loop.index', 'equal', '1'), 'after')).toBe(messages.ruleVariable);
  });

  it('a step output not above, or the count of the loop it is in, isn’t a rule variable', () => {
    expect(issue(rule('steps.note.type', 'equal', 'private'))).toBe(messages.ruleVariable);
    expect(issue(rule('steps.fe.count', 'greater_than', '1'))).toBe(messages.ruleVariable);
  });

  it('a list the trigger doesn’t give is missing data on the For each, as PHP says', () => {
    const graph = loopGraph(rule('loop.index', 'equal', '2'));
    const loop = graph.nodes.find((node) => node.id === 'fe')!;
    loop.data.config = { source: 'cart.line_items' };
    const issue = validateWorkflow({ name: 'Loop', graph }).find((each) => each.nodeId === 'fe');
    expect(issue?.code).toBe('missing_data');
    expect(
      validateWorkflow({ name: 'Loop', graph: loopGraph(rule('loop.index', 'equal', '2')) }).some(
        (each) => each.nodeId === 'fe',
      ),
    ).toBe(false);
  });

  it('an unknown item field is an unknown variable', () => {
    expect(issue(rule('loop.item.nope', 'equal', '1'))).toBe(messages.ruleVariable);
  });

  it('labels a body step’s outputs after the loop as of the last item', () => {
    const after = availableVariables(loopGraph({}), 'after', outputsOf, loopItemOf, factsOf);
    expect(after.find((variable) => variable.key === 'steps.sv.value')?.label).toBe('Amount (last item)');
    expect(fieldsAt(loopGraph({}), 'c', outputsOf, loopItemOf, factsOf).field('loop.item.quantity')?.type).toBe(
      'number',
    );
  });
});

describe('a loop tag outside a body', () => {
  it('says where it works', () => {
    const graph: WorkflowGraph = {
      nodes: [
        { id: 't', kind: 'trigger', position: { x: 0, y: 0 }, data: { block: 'order_status_changed', config: {} } },
        {
          id: 'note',
          kind: 'action',
          position: { x: 0, y: 0 },
          data: { block: 'add_order_note', config: { note: '{{ loop.item.name }}' } },
        },
      ],
      edges: [{ id: 't-note', source: 't', target: 'note' }],
    };
    expect(validateWorkflow({ name: 'Loop', graph }).find((i) => i.nodeId === 'note')).toMatchObject({
      code: 'missing_data',
      message: sprintf(messages.loopOutside, '{{ loop.item.name }}'),
    });
  });
});

describe('card text in a For each', () => {
  const graph = loopGraph(rule('loop.index', 'equal', '2'));
  const at = (id: string) => fieldsAt(graph, id, outputsOf, loopItemOf, factsOf);
  const note = (text: string, id: string) =>
    plainSummary(steps.add_order_note.summary({ type: 'private', note: text }, at(id)));

  it('names the loop item’s fields and its number in the body', () => {
    expect(note('{{ loop.index }}: {{ loop.item.name }} × {{ loop.item.quantity }}', 'c')).toBe(
      'Private note: Item number: Item name × Item quantity',
    );
    expect(plainSummary(steps.set_variable.summary(graph.nodes[2].data.config, at('sv')))).toBe(
      'Amount = Item quantity',
    );
  });

  it('names the outputs read after the loop, and leaves what isn’t there as typed', () => {
    expect(note('{{ steps.fe.count }} items, last {{ steps.sv.value }}', 'after')).toBe(
      'Private note: Items done items, last Amount (last item)',
    );
    expect(note('{{ loop.index }} {{ steps.fe.count }}', 'c')).toBe('Private note: Item number {{ steps.fe.count }}');
    expect(note('{{ loop.index }}', 'after')).toBe('Private note: {{ loop.index }}');
  });
});
