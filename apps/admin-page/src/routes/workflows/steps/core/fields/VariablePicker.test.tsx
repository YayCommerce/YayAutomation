import { act } from 'react';
import { criteriaFeatures } from '@edition/criteria';
import type { StepId, WorkflowGraph } from '@yaymatik/types';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import { factsOf, loopItemOf, outputsOf } from '../..';
import { fieldSource } from '../data';
import { availableVariables, fieldsAt } from '../variables';
import { VariablePicker } from './VariablePicker';
import { VariableScopeContext, type VariableScope } from './variableScope';

// Pro features of the form, the schema and the pickers: groups, comparing with another field, custom field rules.
const pro = criteriaFeatures.groups;

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

let container: HTMLDivElement;
let root: Root;

beforeEach(() => {
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
});

afterEach(() => {
  act(() => root.unmount());
  container.remove();
});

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
const scope: VariableScope = {
  variables: availableVariables(graph, 'm', outputsOf, loopItemOf, factsOf),
  fields: fieldSource('order_created'),
  lists: [],
  trigger: { id: 'order_created', label: 'Order created', kind: 'trigger', provides: ['order', 'customer'] },
  steps: { c: { label: 'Generate coupon', kind: 'action', summary: '10% off' } },
};

/** Opens the picker and returns the dialog. */
function open(blocks: boolean) {
  act(() =>
    root.render(
      <VariableScopeContext.Provider value={scope}>
        <VariablePicker blocks={blocks} onSelect={() => {}}>
          <button type="button">Insert variable</button>
        </VariablePicker>
      </VariableScopeContext.Provider>,
    ),
  );
  act(() => container.querySelector('button')!.click());
  return document.body.querySelector<HTMLElement>('[role="dialog"]')!;
}

const rowNamed = (dialog: HTMLElement, label: string) =>
  [...dialog.querySelectorAll('button')].find((b) => b.querySelector('.font-medium')?.textContent === label);

describe('VariablePicker blocks', () => {
  it.runIf(pro)('lists the product grids under their data item and the coupon box under its step', () => {
    const dialog = open(true);
    act(() => rowNamed(dialog, 'Blocks')!.click());
    const headings = [...dialog.querySelectorAll('p.uppercase')].map((p) => p.textContent);
    expect(headings).toEqual(['Order', 'Site', '10% off']);
    const text = dialog.textContent ?? '';
    expect(text).toContain('Cross-sell products');
    expect(text).toContain('Upsell products');
  });

  it('keeps blocks out of the order’s own fields, and out of fields that take no blocks', () => {
    const withBlocks = open(true);
    act(() => rowNamed(withBlocks, 'Order')!.click());
    expect(withBlocks.textContent).not.toContain('Cross-sell products');

    act(() => root.unmount());
    root = createRoot(container);
    const plain = open(false);
    expect(rowNamed(plain, 'Blocks')).toBeUndefined();
  });
});

describe('VariablePicker in a For each body', () => {
  /** Trigger → For each (order items) → body: Set variable `sv` → note `n`. */
  const loop: WorkflowGraph = {
    nodes: [
      node('t', 'trigger', 'order_status_changed'),
      { ...node('fe', 'action', 'for_each'), data: { block: 'for_each', config: { source: 'order.items' } } },
      {
        ...node('sv', 'action', 'set_variable'),
        parentId: 'fe',
        data: { block: 'set_variable', config: { name: 'Qty', type: 'number', value: '{{ loop.item.quantity }}' } },
      },
      { ...node('n', 'action', 'add_order_note'), parentId: 'fe' },
    ],
    edges: [
      { id: 't-fe', source: 't', target: 'fe' },
      { id: 'fe-sv', source: 'fe', target: 'sv', sourceHandle: 'body' },
      { id: 'sv-n', source: 'sv', target: 'n' },
    ],
  };
  const inBody: VariableScope = {
    variables: availableVariables(loop, 'n', outputsOf, loopItemOf, factsOf),
    fields: fieldsAt(loop, 'n', outputsOf, loopItemOf, factsOf),
    lists: [],
    trigger: { id: 'order_status_changed', label: 'Order status changed', kind: 'trigger', provides: ['order'] },
    steps: { sv: { label: 'Set variable', kind: 'action', summary: 'Qty' } },
  };

  const openIn = (conditionalOnly: boolean) => {
    act(() =>
      root.render(
        <VariableScopeContext.Provider value={inBody}>
          <VariablePicker conditionalOnly={conditionalOnly} onSelect={() => {}}>
            <button type="button">Insert variable</button>
          </VariablePicker>
        </VariableScopeContext.Provider>,
      ),
    );
    act(() => container.querySelector('button')!.click());
    return document.body.querySelector<HTMLElement>('[role="dialog"]')!;
  };
  const groupNames = (dialog: HTMLElement) =>
    [...dialog.querySelectorAll('button .font-medium')].map((label) => label.textContent);

  it('lists the loop item first, with its number and its fields', () => {
    const dialog = openIn(false);
    expect(groupNames(dialog)[0]).toBe('Loop item');
    act(() => rowNamed(dialog, 'Loop item')!.click());
    expect(dialog.textContent).toContain('loop.index');
    expect(dialog.textContent).toContain('loop.item.quantity');
  });

  it('offers a rule the item’s fields and a body step’s value above', () => {
    const dialog = openIn(true);
    expect(groupNames(dialog)).toEqual(expect.arrayContaining(['Loop item', 'Set variable']));
    act(() => rowNamed(dialog, 'Set variable')!.click());
    expect(dialog.textContent).toContain('steps.sv.value');
  });
});
