import { act } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { Workflow } from '@yaymatik/types';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { updateWorkflow } from '../../api/workflow.api';
import { RunLimitDialog } from './RunLimitDialog';

vi.mock('@/components/ui/sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../../api/workflow.api', async (original) => ({
  ...(await original<typeof import('../../api/workflow.api')>()),
  updateWorkflow: vi.fn(),
}));

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

let container: HTMLDivElement;
let root: Root;
const onClose = vi.fn();

const workflow = (perHour: number | null, perDay: number | null) =>
  ({ id: '7', settings: { runLimit: { perHour, perDay } } }) as Workflow;

beforeEach(() => {
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
  onClose.mockReset();
  vi.mocked(updateWorkflow).mockReset();
  vi.mocked(updateWorkflow).mockResolvedValue({ id: '7' } as Workflow);
});

afterEach(() => {
  act(() => root.unmount());
  container.remove();
  document.body.innerHTML = '';
});

async function open(saved: Workflow) {
  await act(async () =>
    root.render(
      <QueryClientProvider client={new QueryClient()}>
        <RunLimitDialog workflow={saved} onClose={onClose} />
      </QueryClientProvider>,
    ),
  );
}

const inputs = () => [...document.body.querySelectorAll('input')] as HTMLInputElement[];
const save = () =>
  [...document.body.querySelectorAll('button')].find((b) => b.textContent === 'Save') as HTMLButtonElement;

async function type(input: HTMLInputElement, value: string) {
  const set = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!;
  await act(async () => {
    set.call(input, value);
    input.dispatchEvent(new Event('input', { bubbles: true }));
  });
}

describe('RunLimitDialog', () => {
  it('starts from the saved limit, empty = none', async () => {
    await open(workflow(100, null));
    expect(inputs().map((input) => input.value)).toEqual(['100', '']);
  });

  it('says runs over the limit are skipped, not delayed, without naming triggers', async () => {
    await open(workflow(null, null));
    const text = document.body.textContent ?? '';
    expect(text).toContain('Runs over the limit are skipped, not delayed.');
    expect(text).toContain("An order or cart skipped this way usually won't start this workflow again.");
    expect(text).toContain('Runs that start at the same moment may go slightly over the limit.');
    expect(text).toContain('last 60 minutes');
    expect(text).toContain('last 24 hours');
  });

  it('saves both fields, an empty one as null', async () => {
    await open(workflow(null, null));
    await type(inputs()[0], '100');
    await act(async () => save().click());

    expect(updateWorkflow).toHaveBeenCalledWith('7', { settings: { runLimit: { perHour: 100, perDay: null } } });
    expect(onClose).toHaveBeenCalled();
  });

  it('clearing a field saves no limit for it', async () => {
    await open(workflow(100, 500));
    await type(inputs()[1], '');
    await act(async () => save().click());

    expect(updateWorkflow).toHaveBeenCalledWith('7', { settings: { runLimit: { perHour: 100, perDay: null } } });
  });

  it.each(['0', '100001', '2.5', 'x'])('refuses %s: a message under the field and no request', async (text) => {
    await open(workflow(null, null));
    await type(inputs()[1], text);

    expect(document.body.textContent).toContain('Enter a whole number from 1 to 100,000');
    expect(save().disabled).toBe(true);
    await act(async () => save().click());
    expect(updateWorkflow).not.toHaveBeenCalled();
  });
});
