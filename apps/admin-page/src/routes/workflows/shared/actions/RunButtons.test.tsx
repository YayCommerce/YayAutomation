import { act } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { RunDetail, Workflow } from '@yaymatik/types';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { toast } from '@/components/ui/sonner';
import { lookupTestSubject, runNow, testRun } from '../../api/workflow.api';
import { RunButtons } from './RunButtons';

vi.mock('@/components/ui/sonner', () => ({ toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn() } }));
vi.mock('../../api/workflow.api', async (original) => ({
  ...(await original<typeof import('../../api/workflow.api')>()),
  runNow: vi.fn(),
  testRun: vi.fn(),
  lookupTestSubject: vi.fn(),
}));

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

let container: HTMLDivElement;
let root: Root;

beforeEach(() => {
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
  vi.mocked(runNow).mockReset();
  vi.mocked(testRun).mockReset();
  vi.mocked(lookupTestSubject).mockReset();
  vi.mocked(toast.warning).mockClear();
  vi.mocked(toast.error).mockClear();
});

afterEach(() => {
  act(() => root.unmount());
  container.remove();
});

const graphOf = (block: string) => ({
  nodes: [{ id: 't', kind: 'trigger', position: { x: 0, y: 0 }, data: { block, config: {} } }],
  edges: [],
});

const workflowWith = (block: string, status: 'active' | 'inactive' = 'active') =>
  ({ id: '7', name: 'Flow', status, everActivated: true, graph: graphOf(block), draft: null }) as unknown as Workflow;

const run = { id: '31', workflowId: '7', status: 'completed', mode: 'test' } as RunDetail;

function render(props: Partial<Parameters<typeof RunButtons>[0]> & { workflow: Workflow }) {
  const onStarted = vi.fn();
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  const block = props.workflow.graph.nodes[0].data.block;
  act(() =>
    root.render(
      <QueryClientProvider client={client}>
        <RunButtons testTrigger={block} onStarted={onStarted} {...props} />
      </QueryClientProvider>,
    ),
  );
  return onStarted;
}

const button = (name: string) =>
  [...document.body.querySelectorAll('button')].find((b) => b.textContent === name) as HTMLButtonElement | undefined;

const click = async (name: string) => {
  await act(async () => button(name)!.click());
};

/** Past the lookup's debounce and its answer. */
const LOOKUP = 500;

const wait = (ms = 0) => act(() => new Promise<void>((resolve) => setTimeout(resolve, ms)));

/** The query's answer renders in an update after the act it arrived in. */
const lookedUp = async () => {
  await wait(LOOKUP);
  await wait();
};

const idInput = () => document.body.querySelector<HTMLInputElement>('[role="dialog"] input')!;

const type = async (text: string) => {
  await act(async () => {
    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!.call(idInput(), text);
    idInput().dispatchEvent(new Event('input', { bubbles: true }));
  });
};

const dialogText = () => document.body.querySelector('[role="dialog"]')?.textContent ?? '';

describe('RunButtons', () => {
  it('shows Run now on a Manual workflow and Test run where the trigger offers it', () => {
    render({ workflow: workflowWith('manual') });
    expect(button('Run now')).toBeDefined();
    expect(button('Test run')).toBeDefined();

    render({ workflow: workflowWith('order_paid') });
    expect(button('Run now')).toBeUndefined();
    expect(button('Test run')).toBeDefined();

    render({ workflow: workflowWith('cart_abandoned') });
    expect(button('Run now')).toBeUndefined();
    expect(button('Test run')).toBeUndefined();
  });

  it('disables Run now while the workflow is off', () => {
    render({ workflow: workflowWith('manual', 'inactive') });
    expect(button('Run now')!.disabled).toBe(true);
  });

  it('starts a live run and opens it', async () => {
    vi.mocked(runNow).mockResolvedValue({ ...run, mode: 'live', status: 'queued' });
    const onStarted = render({ workflow: workflowWith('manual') });
    await click('Run now');
    await wait();
    expect(runNow).toHaveBeenCalledWith('7');
    expect(onStarted).toHaveBeenCalledWith('31');
  });

  it('tests a trigger that picks nothing at once, after saving first', async () => {
    vi.mocked(testRun).mockResolvedValue({ run, matched: true });
    const before = vi.fn().mockResolvedValue(true);
    const onStarted = render({ workflow: workflowWith('manual'), before });
    await click('Test run');
    await wait();
    expect(before).toHaveBeenCalled();
    expect(vi.mocked(before).mock.invocationCallOrder[0]).toBeLessThan(vi.mocked(testRun).mock.invocationCallOrder[0]);
    expect(testRun).toHaveBeenCalledWith('7', 0);
    expect(onStarted).toHaveBeenCalledWith('31');
    expect(toast.warning).not.toHaveBeenCalled();
  });

  it('starts no test when the save fails', async () => {
    const before = vi.fn().mockResolvedValue(false);
    const onStarted = render({ workflow: workflowWith('manual'), before });
    await click('Test run');
    await wait();
    expect(testRun).not.toHaveBeenCalled();
    expect(onStarted).not.toHaveBeenCalled();
  });

  it('pre-fills the newest order, looks up what is typed and sends the id', async () => {
    vi.mocked(lookupTestSubject).mockImplementation(async (_id, subject) =>
      subject === 0 || subject === 12
        ? { pick: 'order', subject: 12, line: '#12 — Jane Doe, $45.00, Processing' }
        : subject === 15
          ? { pick: 'order', subject: 15, line: '#15 — Sam Lee, $9.00, Completed' }
          : { pick: 'order', subject, line: null },
    );
    vi.mocked(testRun).mockResolvedValue({ run, matched: false });
    const onStarted = render({ workflow: workflowWith('order_paid') });
    await click('Test run');
    await lookedUp();
    expect(idInput().value).toBe('12');
    expect(dialogText()).toContain('#12 — Jane Doe, $45.00, Processing');

    await type('999');
    await lookedUp();
    expect(lookupTestSubject).toHaveBeenCalledWith('7', 999);
    expect(dialogText()).toContain('No order with this id');
    expect(button('Run test')!.disabled).toBe(true);

    await type('15');
    await lookedUp();
    expect(dialogText()).toContain('#15 — Sam Lee, $9.00, Completed');
    await click('Run test');
    await wait();
    expect(testRun).toHaveBeenCalledWith('7', 15);
    expect(onStarted).toHaveBeenCalledWith('31');
    expect(toast.warning).toHaveBeenCalledWith(
      'This order doesn’t match the trigger’s filters, so a live run would not start for it. The test ran anyway.',
    );
  });

  it('says when no customer has the id', async () => {
    vi.mocked(lookupTestSubject).mockImplementation(async (_id, subject) => ({
      pick: 'customer',
      subject,
      line: null,
    }));
    render({ workflow: workflowWith('customer_account_created') });
    await click('Test run');
    await wait(50);
    await type('5');
    await lookedUp();
    expect(dialogText()).toContain('No customer with this id');
  });
});
