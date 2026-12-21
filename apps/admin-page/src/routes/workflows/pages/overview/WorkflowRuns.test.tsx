import { act } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { RunListItem } from '@yaymatik/types';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { listRuns } from '../../api/workflow.api';
import { WorkflowRuns } from './WorkflowRuns';

vi.mock('../../api/workflow.api', async (original) => ({
  ...(await original<typeof import('../../api/workflow.api')>()),
  listRuns: vi.fn(),
}));

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

let container: HTMLDivElement;
let root: Root;

beforeEach(() => {
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
  vi.mocked(listRuns).mockReset();
});

afterEach(() => {
  act(() => root.unmount());
  container.remove();
});

const row = (id: string, mode: RunListItem['mode']) =>
  ({
    id,
    mode,
    status: 'completed',
    error: null,
    startedAt: '2026-10-09T15:00:00+00:00',
    subjectLabel: `Order #${id}`,
    subjectUrl: null,
    stepsRun: 2,
  }) as RunListItem;

async function render() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  await act(async () =>
    root.render(
      <QueryClientProvider client={client}>
        <WorkflowRuns workflowId="7" onOpen={() => {}} />
      </QueryClientProvider>,
    ),
  );
}

describe('WorkflowRuns', () => {
  it('says no runs yet, with no docs link', async () => {
    vi.mocked(listRuns).mockResolvedValue({ items: [], total: 0, perPage: 20 });
    await render();
    await vi.waitFor(() => expect(container.textContent).toContain('No runs yet'));
    expect(container.querySelectorAll('a')).toHaveLength(0);
    expect(container.textContent).not.toContain('Learn more');
  });

  it('badges a test run, and the Test runs tab asks for tests only', async () => {
    vi.mocked(listRuns).mockResolvedValue({ items: [row('1', 'live'), row('2', 'test')], total: 2, perPage: 20 });
    await render();
    await vi.waitFor(() => expect(container.querySelectorAll('tbody tr')).toHaveLength(2));
    const [live, test] = [...container.querySelectorAll('tbody tr')];
    expect(live.textContent).not.toContain('Test');
    expect(test.textContent).toContain('Test');
    expect(listRuns).toHaveBeenLastCalledWith('7', 1, [], undefined);

    const tab = [...container.querySelectorAll('button')].find((b) => b.textContent === 'Test runs')!;
    await act(async () => tab.click());
    await vi.waitFor(() => expect(listRuns).toHaveBeenLastCalledWith('7', 1, [], 'test'));
  });
});
