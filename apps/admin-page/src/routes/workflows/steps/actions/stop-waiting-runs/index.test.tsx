import { act } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { Workflow } from '@yaymatik/types';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { stopWaitingRunsStep as step } from '.';
import { listWorkflows } from '../../../api/workflow.api';
import { plainSummary } from '../../core/defineStep';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

vi.mock('../../../api/workflow.api', async (original) => ({
  ...(await original<typeof import('../../../api/workflow.api')>()),
  listWorkflows: vi.fn(),
}));

const list = vi.mocked(listWorkflows);
const workflow = (id: string, name: string) => ({ id, name, status: 'active' }) as unknown as Workflow;
const flush = () => act(async () => void (await new Promise((resolve) => setTimeout(resolve, 0))));

let container: HTMLDivElement;
let root: Root;
let client: QueryClient;

const open = async (config: Record<string, unknown>, onChange = vi.fn()) => {
  const Form = step.Form!;
  await act(async () => {
    root.render(
      <QueryClientProvider client={client}>
        <Form config={config} onChange={onChange} />
      </QueryClientProvider>,
    );
  });
  await flush();
  return onChange;
};

beforeEach(() => {
  list.mockReset();
  client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
});

afterEach(() => {
  act(() => root.unmount());
  container.remove();
});

describe('Stop waiting runs', () => {
  it('says on its card how many workflows it names', () => {
    expect(plainSummary(step.summary({ workflows: [3, 4] }))).toBe('In 2 workflows');
    expect(plainSummary(step.summary({ workflows: [3] }))).toBe('In 1 workflow');
    expect(plainSummary(step.summary({ workflows: [] }))).toBe('In Not set');
  });

  it('needs a workflow and keeps positive ids once, as PHP does', () => {
    expect(step.firstError({ workflows: [] })).toBe('Stop waiting runs needs at least one workflow.');
    expect(step.firstError({ workflows: [3] })).toBeNull();
    expect(step.normalize({ workflows: ['3', 3, 0, -2, 'x', 4.0, true] })).toEqual({ workflows: [3, 4] });
    expect(step.normalize({ workflows: 'all' })).toEqual({ workflows: [] });
    expect(step.defaults()).toEqual({ workflows: [] });
  });

  it('ticks a workflow from the list, read again each time the panel opens', async () => {
    list.mockResolvedValue([workflow('3', 'Win-back'), workflow('4', 'Review request')]);
    const onChange = await open({ workflows: [] });
    expect(container.textContent).toContain('Win-back');

    act(() => document.getElementById('step-field-workflows-4')!.click());
    expect(onChange).toHaveBeenLastCalledWith({ workflows: [4] });

    list.mockResolvedValue([workflow('3', 'Win-back'), workflow('4', 'Review request'), workflow('5', 'Made since')]);
    act(() => root.render(<></>));
    await open({ workflows: [4] });
    expect(list).toHaveBeenCalledTimes(2);
    expect(container.textContent).toContain('Made since');
  });

  it('at 50 ticked, disables the other boxes and says the limit; unticking one enables them again', async () => {
    const ids = Array.from({ length: 51 }, (_, index) => index + 1);
    list.mockResolvedValue(ids.map((id) => workflow(String(id), `Flow ${id}`)));
    const box = (id: number) => document.getElementById(`step-field-workflows-${id}`) as HTMLButtonElement;
    const onChange = await open({ workflows: ids.slice(0, 50) });

    expect(box(51).disabled).toBe(true);
    expect(box(1).disabled).toBe(false);
    expect(container.textContent).toContain('You can choose up to 50 workflows.');

    act(() => box(1).click());
    expect(onChange).toHaveBeenLastCalledWith({ workflows: ids.slice(1, 50) });
    await open({ workflows: ids.slice(1, 50) });
    expect(box(51).disabled).toBe(false);
    expect(container.textContent).not.toContain('You can choose up to 50 workflows.');
  });

  it('shows a deleted workflow by its id, with a button that removes it', async () => {
    list.mockResolvedValue([workflow('3', 'Win-back')]);
    const onChange = await open({ workflows: [3, 9] });

    expect(container.textContent).toContain('Workflow #9 (deleted)');
    const remove = container.querySelector<HTMLButtonElement>('button[aria-label="Remove Workflow #9 (deleted)"]')!;
    act(() => remove.click());
    expect(onChange).toHaveBeenLastCalledWith({ workflows: [3] });
  });
});
