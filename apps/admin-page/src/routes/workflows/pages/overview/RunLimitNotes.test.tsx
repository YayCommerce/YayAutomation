import { act } from 'react';
import type { Workflow } from '@yaymatik/types';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import { RunLimitNotes } from './RunLimitNotes';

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

const show = (perHour: number | null, perDay: number | null, refusedRuns = 0, lastRefusedAt: string | null = null) =>
  act(async () =>
    root.render(
      <RunLimitNotes
        workflow={{ settings: { runLimit: { perHour, perDay } }, refusedRuns, lastRefusedAt } as Workflow}
      />,
    ),
  );

describe('RunLimitNotes', () => {
  it('shows nothing without a limit', async () => {
    await show(null, null);
    expect(container.textContent).toBe('');
  });

  it('names the limit', async () => {
    await show(100, 500);
    expect(container.textContent).toBe('Run limit: 100 per hour, 500 per day');
  });

  it('counts the refused runs with the last time', async () => {
    await show(100, null, 1, '2026-10-12T09:00:00+00:00');
    expect(container.textContent).toMatch(/^Run limit: 100 per hourSkipped 1 run over the limit, last .+\.$/);

    await show(100, null, 7, '2026-10-12T09:00:00+00:00');
    expect(container.textContent).toMatch(/Skipped 7 runs over the limit, last /);
  });
});
