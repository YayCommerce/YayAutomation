import { act } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { Workflow, WorkflowGraph } from '@yaymatik/types';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { updateWorkflow } from '../../api/workflow.api';
import { TransactionalSwitch } from './TransactionalSwitch';

vi.mock('@/components/ui/sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../../api/workflow.api', async (original) => ({
  ...(await original<typeof import('../../api/workflow.api')>()),
  updateWorkflow: vi.fn(),
}));

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

let container: HTMLDivElement;
let root: Root;

const graph = (trigger: string): WorkflowGraph => ({
  nodes: [{ id: 't', kind: 'trigger', position: { x: 0, y: 0 }, data: { block: trigger, config: {} } }],
  edges: [],
});

const workflow = (transactional: boolean, trigger = 'order_created', draft: string | null = null) =>
  ({
    id: '7',
    graph: graph(trigger),
    draft: draft ? graph(draft) : null,
    settings: { runLimit: { perHour: null, perDay: null }, replaces: [], transactional },
  }) as unknown as Workflow;

beforeEach(() => {
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
  vi.mocked(updateWorkflow).mockReset();
  vi.mocked(updateWorkflow).mockResolvedValue({ id: '7' } as Workflow);
});

afterEach(() => {
  act(() => root.unmount());
  container.remove();
  document.body.innerHTML = '';
});

const show = (saved: Workflow) =>
  act(async () =>
    root.render(
      <QueryClientProvider client={new QueryClient()}>
        <TransactionalSwitch workflow={saved} />
      </QueryClientProvider>,
    ),
  );

const toggle = () => container.querySelector('[role="switch"]') as HTMLButtonElement;
const button = (text: string) =>
  [...document.body.querySelectorAll('button')].find((b) => b.textContent === text) as HTMLButtonElement;

describe('TransactionalSwitch', () => {
  it('asks with the risk line before turning on, and saves only on Turn on', async () => {
    await show(workflow(false));
    expect(toggle().getAttribute('aria-checked')).toBe('false');

    await act(async () => toggle().click());
    expect(document.body.textContent).toContain(
      'Customers who unsubscribed or didn’t opt in still get this workflow’s emails, with no unsubscribe link. Use it only for order and account messages, never for offers.',
    );
    expect(updateWorkflow).not.toHaveBeenCalled();

    await act(async () => button('Turn on').click());
    expect(updateWorkflow).toHaveBeenCalledWith('7', { settings: { transactional: true } });
  });

  it('turns off at once', async () => {
    await show(workflow(true));
    await act(async () => toggle().click());

    expect(updateWorkflow).toHaveBeenCalledWith('7', { settings: { transactional: false } });
  });

  it.each([
    ['a cart trigger', workflow(false, 'cart_abandoned')],
    ['a draft moving to one', workflow(false, 'order_created', 'cart_abandoned')],
  ])('is off and can’t turn on with %s', async (_, saved) => {
    await show(saved);

    expect(toggle().disabled).toBe(true);
  });

  it('can still turn off when a draft moved it to a cart trigger', async () => {
    await show(workflow(true, 'order_created', 'cart_abandoned'));

    expect(toggle().disabled).toBe(false);
  });
});
