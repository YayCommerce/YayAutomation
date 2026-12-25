import { act } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { RunDetail, RunItemsPage, RunStepRow, StepId } from '@yaymatik/types';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { toast } from '@/components/ui/sonner';
import { ApiError, getRun, getRunItems, replayRun } from '../../api/workflow.api';
import { RunDetailSheet } from './RunDetailSheet';

// The registry reads the steps of plugins that are off when it loads.
vi.hoisted(() => {
  const automation = window.yayMatikMeta.automation;
  const acme = { module: 'acme', plugin: 'Acme Rewards', outputs: [], facts: [] };
  window.yayMatikMeta = {
    ...window.yayMatikMeta,
    automation: {
      ...automation,
      inactiveSteps: {
        acme_add_points: { ...acme, kind: 'action', label: 'Add reward points' },
        acme_points_earned: { ...acme, kind: 'trigger', label: 'Points earned' },
      },
    },
  } as unknown as Window['yayMatikMeta'];
});

vi.mock('@/components/ui/sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../../api/workflow.api', async (original) => ({
  ...(await original<typeof import('../../api/workflow.api')>()),
  getRun: vi.fn(),
  getRunItems: vi.fn(),
  replayRun: vi.fn(),
}));

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

let container: HTMLDivElement;
let root: Root;

beforeEach(() => {
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
  vi.mocked(toast.error).mockClear();
});

afterEach(() => {
  act(() => root.unmount());
  container.remove();
});

const run: RunDetail = {
  id: '31',
  workflowId: '7',
  versionId: '2',
  triggerId: 'order_status_changed',
  subject: 'order:12',
  subjectLabel: 'Order #12',
  facts: [],
  subjectUrl: 'https://shop.test/wp-admin/post.php?post=12',
  stoppedByOrderUrl: null,
  graph: null,
  canReplay: false,
  replayBlocked: null,
  status: 'completed',
  error: null,
  waitUntil: null,
  parentRunId: null,
  rootRunId: '31',
  depth: 0,
  mode: 'live',
  startedAt: '2026-10-09T15:00:00+00:00',
  finishedAt: '2026-10-09T15:00:02+00:00',
  steps: [
    {
      id: '1',
      runId: '31',
      stepId: 'mail',
      iteration: 0,
      status: 'completed',
      input: {},
      output: { to: 'a@b.com' },
      error: null,
      handle: null,
      attempt: 1,
      startedAt: '2026-10-09T15:00:01+00:00',
      finishedAt: '2026-10-09T15:00:02+00:00',
      stepType: 'send_email',
      handleLabel: null,
      retries: 0,
      nextTryAt: null,
      held: null,
    },
    { ...({} as RunDetail['steps'][number]), id: '2', status: 'completed', input: {}, output: {}, stepType: null },
  ],
};

async function open(runId: string) {
  const onClose = vi.fn();
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  await act(async () =>
    root.render(
      <QueryClientProvider client={client}>
        <RunDetailSheet workflowId="7" runId={runId} onClose={onClose} />
      </QueryClientProvider>,
    ),
  );
  return onClose;
}

describe('RunDetailSheet', () => {
  it('shows the subject, the trigger and each step that ran with its result', async () => {
    vi.mocked(getRun).mockResolvedValue(run);
    const onClose = await open('31');

    const sheet = document.body.querySelector('[data-slot="sheet-content"]')!;
    await vi.waitFor(() => expect(sheet.querySelector('a')?.textContent).toBe('Order #12'));
    const lines = [...sheet.querySelectorAll('li')].map((li) => li.textContent);
    expect(lines).toHaveLength(3);
    expect(lines[0]).toContain('Order status changed');
    expect(lines[1]).toContain('Sent to a@b.com');
    expect(lines[2]).toContain('Removed step');
    expect(onClose).not.toHaveBeenCalled();
  });

  it('shows the last error and when the next try is, for a step waiting to try again', async () => {
    const waiting = {
      ...run.steps[0],
      status: 'waiting' as const,
      output: {},
      error: 'Couldn’t send the email.',
      attempt: 1,
      retries: 3,
      nextTryAt: '2026-10-09T15:01:00+00:00',
      finishedAt: null,
    };
    vi.mocked(getRun).mockResolvedValue({ ...run, status: 'waiting', steps: [waiting] });
    await open('31');
    const sheet = document.body.querySelector('[data-slot="sheet-content"]')!;
    await vi.waitFor(() => expect(sheet.querySelectorAll('li')).toHaveLength(2));
    const line = sheet.querySelectorAll('li')[1].textContent;
    expect(line).toContain('Couldn’t send the email.');
    expect(line).toMatch(/Tried 1 of 4 times\. Next try at Oct 9/);
  });

  describe('Replay run', () => {
    const failed = { ...run, status: 'failed' as const, error: 'Couldn’t send the email.', canReplay: true };
    const button = () =>
      [...document.body.querySelectorAll('button')].find((each) => each.textContent === 'Replay run');

    it('is not offered on a run that has not failed', async () => {
      vi.mocked(getRun).mockResolvedValueOnce(run);
      await open('31');
      await vi.waitFor(() => expect(document.body.querySelectorAll('li').length).toBeGreaterThan(1));
      expect(button()).toBeUndefined();
    });

    it('queues the failed run once confirmed, and shows the run it answers with', async () => {
      vi.mocked(getRun).mockResolvedValue(failed);
      vi.mocked(replayRun).mockResolvedValue({ ...failed, status: 'queued', error: null, canReplay: false });
      await open('31');
      await vi.waitFor(() => expect(button()).toBeDefined());
      await act(async () => button()!.click());
      expect(replayRun).not.toHaveBeenCalled();
      expect(document.body.textContent).toContain('Emails already sent and coupons already made are not repeated');
      const confirm = [...document.body.querySelectorAll('[data-slot="alert-dialog-content"] button')].find(
        (each) => each.textContent === 'Replay run',
      )!;
      await act(async () => (confirm as HTMLElement).click());
      expect(replayRun).toHaveBeenCalledWith('31');
      await vi.waitFor(() => expect(toast.success).toHaveBeenCalledWith('The run is queued.'));
    });

    it('is disabled with the reason when the run can’t go again', async () => {
      vi.mocked(getRun).mockResolvedValue({
        ...failed,
        canReplay: false,
        replayBlocked: 'Turn the workflow on to run this again.',
      });
      await open('31');
      await vi.waitFor(() => expect(button()).toBeDefined());
      expect(button()!.disabled).toBe(true);
      expect(document.body.textContent).toContain('Turn the workflow on to run this again.');
    });
  });

  it.each([
    ['delivered', 'Delivered'],
    ['opened', 'Opened'],
    ['clicked', 'Clicked'],
    ['bounced', 'Bounced'],
    ['failed', 'Failed'],
  ])('shows a step’s %s email under its result', async (status, label) => {
    const delivery = { status, at: '2026-10-09T15:05:00+00:00', reason: '550 No such user here' };
    vi.mocked(getRun).mockResolvedValue({ ...run, steps: [{ ...run.steps[0], output: { to: 'a@b.com', delivery } }] });
    await open('31');
    const sheet = document.body.querySelector('[data-slot="sheet-content"]')!;
    await vi.waitFor(() => expect(sheet.querySelectorAll('li')).toHaveLength(2));
    const line = sheet.querySelectorAll('li')[1].querySelectorAll('p')[1];
    expect(line.textContent).toMatch(new RegExp(`^${label} · Oct 9`));
    expect(line.className).toContain(
      ['bounced', 'failed'].includes(status) ? 'text-destructive' : 'text-muted-foreground',
    );
    expect(!!line.querySelector('svg'), 'the reason on hover').toBe(['bounced', 'failed'].includes(status));
  });

  it.each([
    ['sent', 'completed'],
    ['failed', 'failed'],
  ] as const)('shows no delivery line for a %s email on a %s step', async (status, stepStatus) => {
    vi.mocked(getRun).mockResolvedValue({
      ...run,
      steps: [
        {
          ...run.steps[0],
          status: stepStatus,
          output: { to: 'a@b.com', delivery: { status, at: '2026-10-09T15:05:00+00:00' } },
        },
      ],
    });
    await open('31');
    const sheet = document.body.querySelector('[data-slot="sheet-content"]')!;
    await vi.waitFor(() => expect(sheet.querySelectorAll('li')).toHaveLength(2));
    expect(sheet.querySelectorAll('li')[1].textContent).not.toMatch(/(Sent|Failed) · /);
  });

  it('shows the trigger facts under the trigger', async () => {
    vi.mocked(getRun).mockResolvedValue({
      ...run,
      facts: [
        { label: 'Points earned', value: '42' },
        { label: 'Tier', value: 'Gold' },
      ],
    });
    await open('31');
    const sheet = document.body.querySelector('[data-slot="sheet-content"]')!;
    await vi.waitFor(() => expect(sheet.querySelector('li')?.textContent).toContain('Points earned: 42, Tier: Gold'));
  });

  it('names a trigger and an action of a plugin that is off, greyed like the canvas', async () => {
    vi.mocked(getRun).mockResolvedValue({
      ...run,
      triggerId: 'acme_points_earned',
      steps: [{ ...run.steps[0], stepType: 'acme_add_points' as StepId, output: {} }],
    });
    await open('31');
    const sheet = document.body.querySelector('[data-slot="sheet-content"]')!;
    await vi.waitFor(() => expect(sheet.querySelectorAll('li')).toHaveLength(2));
    const [trigger, action] = sheet.querySelectorAll('li');
    expect(trigger.textContent).toContain('Points earned');
    expect(action.textContent).toContain('Add reward points');
    expect(sheet.textContent).not.toContain('Removed step');
    expect(trigger.querySelector('[aria-hidden]')?.className).toContain('grayscale');
    expect(action.querySelector('[aria-hidden]')?.className).toContain('grayscale');
  });

  it('says "Removed step" for a step id no plugin knows', async () => {
    vi.mocked(getRun).mockResolvedValue({
      ...run,
      steps: [{ ...run.steps[0], stepType: 'gone_step' as StepId, output: {} }],
    });
    await open('31');
    const sheet = document.body.querySelector('[data-slot="sheet-content"]')!;
    await vi.waitFor(() => expect(sheet.querySelectorAll('li')).toHaveLength(2));
    expect(sheet.querySelectorAll('li')[1].textContent).toContain('Removed step');
  });

  it('links the order that stopped a cart run', async () => {
    const viewOrder = (sheet: Element) =>
      [...sheet.querySelectorAll('a')].find((link) => link.textContent === 'View order');
    const orderUrl = 'https://shop.test/wp-admin/admin.php?page=wc-orders&id=52';
    vi.mocked(getRun).mockResolvedValue({
      ...run,
      subjectLabel: 'a@b.com',
      subjectUrl: null,
      status: 'cancelled',
      error: 'The shopper placed order #52.',
      stoppedByOrderUrl: orderUrl,
    });
    await open('31');
    const sheet = document.body.querySelector('[data-slot="sheet-content"]')!;
    await vi.waitFor(() => expect(viewOrder(sheet)?.getAttribute('href')).toBe(orderUrl));
    expect(sheet.textContent).toContain('The shopper placed order #52.');
  });

  it('shows no order link on a run no order stopped', async () => {
    vi.mocked(getRun).mockResolvedValue(run);
    await open('31');
    const sheet = document.body.querySelector('[data-slot="sheet-content"]')!;
    await vi.waitFor(() => expect(sheet.querySelector('a')?.textContent).toBe('Order #12'));
    expect(sheet.textContent).not.toContain('View order');
  });

  it('links the run a Call workflow step started, and the run that called this one', async () => {
    const calledUrl = 'https://shop.test/wp-admin/admin.php?page=yaymatik#/workflows/9?run=44';
    vi.mocked(getRun).mockResolvedValue({
      ...run,
      subjectLabel: 'Called by Run #12 of “Parent”',
      subjectUrl: 'https://shop.test/wp-admin/admin.php?page=yaymatik#/workflows/3?run=12',
      steps: [
        {
          ...run.steps[0],
          stepType: 'call_workflow',
          output: { run_id: 44 },
          calledRun: { id: '44', workflowId: '9', label: 'Run #44 of “Child”', url: calledUrl },
        },
      ],
    });
    await open('31');
    const sheet = document.body.querySelector('[data-slot="sheet-content"]')!;
    await vi.waitFor(() => expect(sheet.querySelector('a')?.textContent).toBe('Called by Run #12 of “Parent”'));
    const link = [...sheet.querySelectorAll('a')].find((each) => each.textContent === 'Run #44 of “Child”');
    expect(link?.getAttribute('href')).toBe(calledUrl);
  });

  describe('a For each', () => {
    const note = (id: string, path: string): RunStepRow => ({
      ...run.steps[0],
      id,
      stepId: 'note',
      stepType: 'add_order_note',
      input: { note: `Note ${path}` },
      output: {},
    });
    const items = (from: number, to: number, count: number): RunItemsPage => ({
      count,
      page: Math.ceil(from / 20),
      pages: Math.ceil(count / 20),
      list: Array.from({ length: to - from + 1 }, (_, i) => ({
        index: from + i,
        path: String(from + i),
        steps: [note(String(100 + from + i), String(from + i))],
      })),
    });
    const loop = (overrides: Partial<RunStepRow>): RunDetail => ({
      ...run,
      steps: [
        {
          ...run.steps[0],
          id: '5',
          stepId: 'loop',
          stepType: 'for_each',
          input: { source: 'order.items' },
          output: { count: 2 },
          items: items(1, 2, 2),
          currentItem: null,
          ...overrides,
        },
      ],
    });
    const sheet = () => document.body.querySelector('[data-slot="sheet-content"]')!;
    const itemButtons = () =>
      [...sheet().querySelectorAll('button')].filter((b) => /^Item \d+$/.test(b.textContent ?? ''));

    it('says how many items it went through and lists each with its steps, the first open', async () => {
      vi.mocked(getRun).mockResolvedValue(loop({}));
      await open('31');
      await vi.waitFor(() => expect(itemButtons()).toHaveLength(2));

      expect(sheet().textContent).toContain('2 items');
      expect(itemButtons().map((b) => b.getAttribute('aria-expanded'))).toEqual(['true', 'false']);
      expect(sheet().textContent).toContain('Note 1');
      expect(sheet().textContent).not.toContain('Note 2');
      act(() => itemButtons()[1].click());
      expect(sheet().textContent).toContain('Note 2');
      expect(sheet().textContent).not.toContain('Page 1');
    });

    it('names the order or customer each item was, with a link while it exists', async () => {
      const shown = loop({});
      shown.steps[0].items!.list[0].item = {
        label: 'Order #1012',
        url: 'https://example.test/order/12',
        deleted: false,
      };
      shown.steps[0].items!.list[1].item = { label: 'Order #13 (deleted)', url: null, deleted: true };
      vi.mocked(getRun).mockResolvedValue(shown);
      await open('31');
      await vi.waitFor(() => expect(itemButtons()).toHaveLength(2));

      const link = [...sheet().querySelectorAll('a')].find((a) => a.textContent === 'Order #1012');
      expect(link?.getAttribute('href')).toBe('https://example.test/order/12');
      expect(sheet().textContent).toContain('Order #13 (deleted)');
      expect([...sheet().querySelectorAll('a')].some((a) => a.textContent === 'Order #13 (deleted)')).toBe(false);
    });

    it('shows why it stopped early as a muted note', async () => {
      vi.mocked(getRun).mockResolvedValue(loop({ error: 'Stopped after 10 items, the limit per run.' }));
      await open('31');
      await vi.waitFor(() => expect(itemButtons()).toHaveLength(2));

      const noteLine = [...sheet().querySelectorAll('p')].find((p) => p.textContent?.startsWith('Stopped after'));
      expect(noteLine?.className).toContain('text-muted-foreground');
    });

    it.each([
      ['running', 'On item 2'],
      ['waiting', 'Waiting in item 2'],
    ] as const)('names the item it is on while the run is %s', async (status, text) => {
      vi.mocked(getRun).mockResolvedValue({
        ...loop({ status: 'running', currentItem: 2, finishedAt: null }),
        status,
        finishedAt: null,
      });
      await open('31');
      await vi.waitFor(() => expect(sheet().textContent).toContain(text));
    });

    it('says 0 items and lists none when its body ran no step', async () => {
      vi.mocked(getRun).mockResolvedValue(loop({ output: { count: 3 }, items: items(1, 0, 0) }));
      await open('31');
      await vi.waitFor(() => expect(sheet().textContent).toContain('3 items'));
      expect(itemButtons()).toHaveLength(0);
    });

    it('reads a loop’s items inside an item when that item is shown', async () => {
      const inner: RunStepRow = {
        ...run.steps[0],
        id: '9',
        stepId: 'inner',
        stepType: 'for_each',
        items: null,
        output: { count: 2 },
      };
      const outer = items(1, 2, 2);
      outer.list[0].steps = [inner];
      outer.list[1].steps = [{ ...inner, id: '10' }];
      vi.mocked(getRun).mockResolvedValue(loop({ items: outer }));
      vi.mocked(getRunItems).mockClear();
      vi.mocked(getRunItems).mockResolvedValue({
        ...items(1, 2, 2),
        list: items(1, 2, 2).list.map((item) => ({ ...item, path: `1.${item.index}` })),
      });
      await open('31');

      await vi.waitFor(() => expect(itemButtons()).toHaveLength(4));
      expect(getRunItems).toHaveBeenCalledTimes(1);
      expect(getRunItems).toHaveBeenCalledWith('31', '9', 1);
    });

    it('pages through 45 items, 20 at a time', async () => {
      vi.mocked(getRun).mockResolvedValue(loop({ items: items(1, 20, 45), output: { count: 45 } }));
      let answer: (page: RunItemsPage) => void = () => {};
      vi.mocked(getRunItems).mockImplementationOnce(() => new Promise((resolve) => (answer = resolve)));
      vi.mocked(getRunItems).mockResolvedValue(items(41, 45, 45));
      await open('31');
      await vi.waitFor(() => expect(itemButtons()).toHaveLength(20));
      expect(sheet().textContent).toContain('Page 1 of 3');
      const next = sheet().querySelector<HTMLButtonElement>('[aria-label="Next page"]')!;

      await act(async () => next.click());
      expect(itemButtons(), 'page 1 isn’t shown as page 2').toHaveLength(0);
      expect(next.disabled).toBe(true);
      await act(async () => answer(items(21, 40, 45)));
      await vi.waitFor(() => expect(itemButtons()[0].textContent).toBe('Item 21'));
      expect(getRunItems).toHaveBeenCalledWith('31', '5', 2);
      expect(sheet().textContent).toContain('Page 2 of 3');

      await act(async () => next.click());
      await vi.waitFor(() => expect(itemButtons()).toHaveLength(5));
      expect(next.disabled).toBe(true);
    });

    it.each([
      ['Next → Previous → Next', ['next', 'previous', 'next'], 'Item 21', 2],
      ['Previous → Next → Previous after page 2', ['next', 'previous', 'next', 'previous'], 'Item 1', 1],
    ] as const)('keeps paging after %s', async (_name, clicks, first, page) => {
      vi.mocked(getRun).mockResolvedValue(loop({ items: items(1, 20, 45), output: { count: 45 } }));
      vi.mocked(getRunItems).mockReset();
      vi.mocked(getRunItems).mockImplementation(async (_run, _row, asked) =>
        asked === 2 ? items(21, 40, 45) : items(41, 45, 45),
      );
      await open('31');
      await vi.waitFor(() => expect(itemButtons()).toHaveLength(20));
      const button = (which: 'next' | 'previous') =>
        sheet().querySelector<HTMLButtonElement>(`[aria-label="${which === 'next' ? 'Next' : 'Previous'} page"]`)!;

      for (const click of clicks) {
        await vi.waitFor(() => expect(button(click).disabled, `${click} enabled`).toBe(false));
        await act(async () => button(click).click());
      }
      await vi.waitFor(() => expect(itemButtons()[0].textContent).toBe(first));
      expect(sheet().textContent).toContain(`Page ${page} of 3`);
      await vi.waitFor(() => expect(button('next').disabled, 'Next enabled at the end').toBe(false));
      expect(button('previous').disabled).toBe(page === 1);
    });
  });

  describe('a test run', () => {
    const tested = (steps: RunStepRow[], overrides: Partial<RunDetail> = {}): RunDetail => ({
      ...run,
      mode: 'test',
      steps,
      ...overrides,
    });
    const lines = () =>
      [...document.body.querySelectorAll('[data-slot="sheet-content"] li')].map((li) => li.textContent);

    it('has the banner, and each held-back step says so', async () => {
      vi.mocked(getRun).mockResolvedValue(
        tested([
          { ...run.steps[0], output: { to: 'jane@example.com', 'test-run': 'effect' } },
          {
            ...run.steps[0],
            id: '2',
            stepType: 'add_order_note',
            input: { note: 'Hi' },
            output: { 'test-run': 'effect' },
          },
          {
            ...run.steps[0],
            id: '3',
            stepType: 'wait',
            input: { amount: 1, unit: 'days' },
            output: { 'test-run': 'wait' },
          },
        ]),
      );
      await open('31');
      await vi.waitFor(() => expect(lines()).toHaveLength(4));
      expect(document.body.textContent).toContain('Test run — nothing was sent or changed');
      expect(lines()[1]).toContain('Would send to jane@example.com');
      expect(lines()[1]).not.toContain('Sent to');
      expect(lines()[1]).toContain('Not done — test run');
      expect(lines()[2]).toContain('Not done — test run');
      expect(lines()[3]).toContain('Didn’t wait — test run');
      expect(lines()[3]).not.toContain('resumed');
    });

    it('leaves a live run as it was: "Sent to", no banner', async () => {
      vi.mocked(getRun).mockResolvedValue(run);
      await open('31');
      await vi.waitFor(() => expect(lines()).toHaveLength(3));
      expect(lines()[1]).toContain('Sent to a@b.com');
      expect(lines()[1]).not.toContain('Would send');
      expect(document.body.textContent).not.toContain('Test run — nothing was sent or changed');
    });

    it('says where the loop cap stopped a loop', async () => {
      vi.mocked(getRun).mockResolvedValue(
        tested([
          {
            ...run.steps[0],
            id: '5',
            stepType: 'for_each',
            input: { source: 'order.items' },
            output: { count: 20, 'test-run': 'items' },
            error: 'Test run: stopped at 20 loop items.',
            items: { count: 0, page: 1, pages: 1, list: [] },
            currentItem: null,
          },
        ]),
      );
      await open('31');
      await vi.waitFor(() => expect(lines()).toHaveLength(2));
      expect(lines()[1]).toContain('20 items');
      expect(lines()[1]).toContain('Test run: stopped at 20 loop items.');
    });

    it('offers no Replay on a failed test, only a new test', async () => {
      vi.mocked(getRun).mockResolvedValue(
        tested([run.steps[0]], {
          status: 'failed',
          error: 'Couldn’t send the email.',
          canReplay: false,
          replayBlocked: 'Start a new test run.',
        }),
      );
      await open('31');
      await vi.waitFor(() => expect(document.body.textContent).toContain('Start a new test run.'));
      expect([...document.body.querySelectorAll('button')].some((b) => b.textContent === 'Replay run')).toBe(false);
    });
  });

  it('reads a queued run again until it ends, then stops', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true });
    try {
      vi.mocked(getRun)
        .mockReset()
        .mockResolvedValueOnce({ ...run, status: 'queued', steps: [] })
        .mockResolvedValue(run);
      await open('31');
      await vi.waitFor(() => expect(getRun).toHaveBeenCalledTimes(1));
      await act(() => vi.advanceTimersByTimeAsync(2100));
      await vi.waitFor(() => expect(getRun).toHaveBeenCalledTimes(2));
      await act(() => vi.advanceTimersByTimeAsync(6000));
      expect(getRun).toHaveBeenCalledTimes(2);
    } finally {
      vi.useRealTimers();
    }
  });

  it('says "Run not found." and closes for a missing run or another workflow’s run', async () => {
    vi.mocked(getRun).mockRejectedValue(new ApiError('Run not found.', 404));
    const closeMissing = await open('99');
    await vi.waitFor(() => expect(closeMissing).toHaveBeenCalled());
    expect(toast.error).toHaveBeenCalledWith('Run not found.', expect.anything());

    vi.mocked(toast.error).mockClear();
    vi.mocked(getRun).mockResolvedValue({ ...run, workflowId: '8' });
    const closeOther = await open('31');
    await vi.waitFor(() => expect(closeOther).toHaveBeenCalled());
    expect(toast.error).toHaveBeenCalledWith('Run not found.', expect.anything());
  });
});
