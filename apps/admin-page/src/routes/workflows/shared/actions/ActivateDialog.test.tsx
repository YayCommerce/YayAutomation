import { act } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { listSimilarWorkflows } from '../../api/workflow.api';
import { ActivateDialog } from './WorkflowActions';

vi.mock('../../api/workflow.api', async (original) => ({
  ...(await original<typeof import('../../api/workflow.api')>()),
  listSimilarWorkflows: vi.fn(),
}));

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

let container: HTMLDivElement;
let root: Root;
let client: QueryClient;

beforeEach(() => {
  vi.mocked(listSimilarWorkflows).mockReset();
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
  client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
});

afterEach(() => {
  act(() => root.unmount());
  container.remove();
});

const dialog = (open: boolean) =>
  root.render(
    <QueryClientProvider client={client}>
      <ActivateDialog
        open={open}
        onOpenChange={() => {}}
        onConfirm={() => {}}
        pending={false}
        workflowId="7"
        name="Thanks"
      />
    </QueryClientProvider>,
  );

const tick = () => act(() => new Promise((resolve) => setTimeout(resolve, 0)));

/** Renders, then lets the answer arrive: a busy run can take more than one tick. A request that never answers stops after 20. */
const render = async (open: boolean) => {
  act(() => dialog(open));
  await tick();
  for (let i = 0; i < 20 && client.isFetching(); i++) await tick();
  await tick();
};

const notice = () => document.body.querySelector('[role="dialog"] [data-slot="alert"]')?.textContent ?? null;
const activate = () =>
  [...document.body.querySelectorAll<HTMLButtonElement>('[role="dialog"] button')].find(
    (button) => button.textContent === 'Activate',
  )!;

describe('ActivateDialog notice', () => {
  it('names one active workflow doing the same job', async () => {
    vi.mocked(listSimilarWorkflows).mockResolvedValue([{ id: '3', name: 'First-order thank-you' }]);
    await render(true);
    expect(notice()).toBe(
      '“First-order thank-you” is already active and does a similar job. Both can run for the same event, so people may get two messages.',
    );
    expect(activate().disabled).toBe(false);
  });

  it('names several', async () => {
    vi.mocked(listSimilarWorkflows).mockResolvedValue([
      { id: '3', name: 'A' },
      { id: '4', name: 'B' },
    ]);
    await render(true);
    expect(notice()).toBe(
      '“A”, “B” are already active and do a similar job. They can all run for the same event, so people may get several messages.',
    );
  });

  it('shows nothing when there is none, while it loads, or when it fails', async () => {
    vi.mocked(listSimilarWorkflows).mockResolvedValue([]);
    await render(true);
    expect(notice()).toBeNull();

    act(() => root.unmount());
    root = createRoot(container);
    client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    vi.mocked(listSimilarWorkflows).mockReturnValue(new Promise(() => {}));
    await render(true);
    expect(notice()).toBeNull();
    expect(activate().disabled).toBe(false);

    act(() => root.unmount());
    root = createRoot(container);
    client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    vi.mocked(listSimilarWorkflows).mockRejectedValue(new Error('offline'));
    await render(true);
    expect(notice()).toBeNull();
    expect(activate().disabled).toBe(false);
  });

  it('reads the server on each opening, not before', async () => {
    vi.mocked(listSimilarWorkflows).mockResolvedValue([]);
    await render(false);
    expect(listSimilarWorkflows).not.toHaveBeenCalled();
    await render(true);
    await render(false);
    await render(true);
    expect(listSimilarWorkflows).toHaveBeenCalledTimes(2);
  });

  it('never shows the last opening’s answer once the server has changed', async () => {
    vi.mocked(listSimilarWorkflows).mockResolvedValue([{ id: '3', name: 'Old match' }]);
    await render(true);
    expect(notice()).toContain('Old match');
    await render(false);

    let answer!: (list: []) => void;
    vi.mocked(listSimilarWorkflows).mockReturnValue(new Promise((resolve) => (answer = resolve)));
    act(() => dialog(true));
    expect(notice()).toBeNull();
    await act(async () => answer([]));
    expect(notice()).toBeNull();
  });
});
