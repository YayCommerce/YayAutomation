import { act } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { RunDetail } from '@yaymatik/types';
import { createRoot } from 'react-dom/client';
import { describe, expect, it, vi } from 'vitest';

import { replayRun } from './workflow.api';
import { useReplayRunMutation, workflowKeys } from './workflow.query';

vi.mock('./workflow.api', async (original) => ({
  ...(await original<typeof import('./workflow.api')>()),
  replayRun: vi.fn(),
}));

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

describe('useReplayRunMutation', () => {
  it('reads the workflow again with the runs and the list, so "Last run" no longer says Failed', async () => {
    vi.mocked(replayRun).mockResolvedValue({ id: '31' } as RunDetail);
    const client = new QueryClient();
    const invalidated = vi.spyOn(client, 'invalidateQueries');
    let replay!: ReturnType<typeof useReplayRunMutation>['mutateAsync'];
    function Harness() {
      replay = useReplayRunMutation('7').mutateAsync;
      return null;
    }
    const root = createRoot(document.createElement('div'));
    await act(async () =>
      root.render(
        <QueryClientProvider client={client}>
          <Harness />
        </QueryClientProvider>,
      ),
    );
    await act(async () => void (await replay('31')));
    act(() => root.unmount());

    const keys = invalidated.mock.calls.map(([filters]) => filters?.queryKey);
    expect(keys).toContainEqual(workflowKeys.detail('7'));
    expect(keys).toContainEqual(workflowKeys.runs('7'));
    expect(keys).toContainEqual(workflowKeys.list());
  });
});
