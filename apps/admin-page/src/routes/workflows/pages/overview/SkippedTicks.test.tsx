import { act } from 'react';
import type { Workflow } from '@yaymatik/types';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import { SkippedTicks } from './SkippedTicks';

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

const show = (skippedTicks: number, lastSkippedAt: string | null) =>
  act(async () => root.render(<SkippedTicks workflow={{ skippedTicks, lastSkippedAt } as Workflow} />));

describe('SkippedTicks', () => {
  it('shows nothing when no tick was skipped', async () => {
    await show(0, null);
    expect(container.textContent).toBe('');
  });

  it('counts the skipped ticks and says why', async () => {
    await show(1, '2026-10-12T09:00:00+00:00');
    expect(container.textContent).toMatch(/^Skipped 1 tick, last .+: the previous run was still going\.$/);

    await show(3, '2026-10-12T09:00:00+00:00');
    expect(container.textContent).toMatch(/^Skipped 3 ticks, last /);
  });
});
