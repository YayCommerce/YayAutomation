import { act } from 'react';
import type { WorkflowNodeData } from '@yaymatik/types';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { CARD_WIDTH, nodeWidth } from '../../model/graph';
import { NodeCardView } from './NodeCardView';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

const updateNodeInternals = vi.hoisted(() => vi.fn());

vi.mock('@xyflow/react', async (importActual) => ({
  ...(await importActual<typeof import('@xyflow/react')>()),
  Handle: () => null,
  useUpdateNodeInternals: () => updateNodeInternals,
}));

const switchNode = (cases: { id: string; label: string }[]): WorkflowNodeData => ({
  block: 'switch',
  config: { cases: cases.map((item) => ({ ...item, match: 'all', rules: [] })) },
});

describe('NodeCardView', () => {
  let container: HTMLDivElement;
  let root: Root;
  const render = (data: WorkflowNodeData) =>
    act(() => root.render(<NodeCardView id="sw" type="condition" data={data} />));

  beforeEach(() => {
    updateNodeInternals.mockClear();
    container = document.createElement('div');
    document.body.append(container);
    root = createRoot(container);
  });
  afterEach(() => {
    act(() => root.unmount());
    container.remove();
  });

  it('has React Flow measure its handles again when they change, not when only a label does', () => {
    const a = { id: 'case-a', label: 'A' };
    const b = { id: 'case-b', label: 'B' };
    render(switchNode([a]));
    expect(updateNodeInternals).not.toHaveBeenCalled();

    render(switchNode([a, b]));
    render(switchNode([b, a]));
    render(switchNode([b]));
    expect(updateNodeInternals.mock.calls).toEqual([['sw'], ['sw'], ['sw']]);

    render(switchNode([{ ...b, label: 'Renamed' }]));
    expect(updateNodeInternals).toHaveBeenCalledTimes(3);
  });

  it('says what a loop over orders changes for its steps, and nothing for a loop over order items', () => {
    const loop = (source: string) =>
      act(() => root.render(<NodeCardView id="fe" type="action" data={{ block: 'for_each', config: { source } }} />));
    loop('steps.go.orders');
    expect(container.textContent).toContain('Inside this loop, Order and Customer mean each item’s.');
    loop('steps.go.customers');
    expect(container.textContent).toContain('Inside this loop, Customer means each item’s.');
    loop('order.items');
    expect(container.textContent).not.toContain('Inside this loop');
  });

  it('grows with its paths', () => {
    const width = () => (container.firstElementChild as HTMLElement).style.width;
    render(switchNode([{ id: 'a', label: 'A' }]));
    expect(width()).toBe(`${CARD_WIDTH}px`);
    render(switchNode(['a', 'b', 'c', 'd', 'e'].map((id) => ({ id, label: id }))));
    expect(width()).toBe(`${nodeWidth(6)}px`);
  });
});
