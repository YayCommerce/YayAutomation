import { act } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { Workflow } from '@yaymatik/types';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { listWorkflows } from '../../../api/workflow.api';
import { CallWorkflowForm } from './Form';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

vi.mock('../../../api/workflow.api', async (original) => ({
  ...(await original<typeof import('../../../api/workflow.api')>()),
  listWorkflows: vi.fn(),
}));

const workflow = (id: string, name: string, block: string, inputs: unknown[] = [], status = 'active') =>
  ({
    id,
    name,
    status,
    graph: {
      nodes: [{ id: 't', kind: 'trigger', position: { x: 0, y: 0 }, data: { block, config: { inputs } } }],
      edges: [],
    },
  }) as unknown as Workflow;

const flush = () => act(async () => void (await new Promise((resolve) => setTimeout(resolve, 0))));

let container: HTMLDivElement;
let root: Root;

const show = async (config = { workflow: '', inputs: {} as Record<string, string> }, onChange = vi.fn()) => {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  await act(async () => {
    root.render(
      <QueryClientProvider client={client}>
        <CallWorkflowForm config={config} onChange={onChange} />
      </QueryClientProvider>,
    );
  });
  await flush();
  return onChange;
};

beforeEach(() => {
  Element.prototype.scrollIntoView = vi.fn();
  globalThis.ResizeObserver ??= class {
    observe() {}
    unobserve() {}
    disconnect() {}
  } as never;
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
});

afterEach(() => {
  act(() => root.unmount());
  container.remove();
  vi.mocked(listWorkflows).mockReset();
});

describe('CallWorkflowForm', () => {
  it('fetches the workflows itself, as when the editor is opened directly', async () => {
    vi.mocked(listWorkflows).mockResolvedValue([]);

    await show();

    expect(listWorkflows).toHaveBeenCalledTimes(1);
  });

  it('shows a retry when the list cannot be loaded', async () => {
    vi.mocked(listWorkflows).mockRejectedValue(new Error('down'));

    await show();

    expect(container.textContent).toContain('The workflows could not be loaded.');
    vi.mocked(listWorkflows).mockResolvedValue([]);
    await act(async () => [...container.querySelectorAll('button')].find((b) => b.textContent === 'Retry')?.click());
    await flush();
    expect(listWorkflows).toHaveBeenCalledTimes(2);
  });

  it('draws one mapping field per declared input of the chosen workflow, and names stale keys', async () => {
    vi.mocked(listWorkflows).mockResolvedValue([
      workflow('7', 'Child', 'called_by', [{ label: 'Qty', key: 'qty', type: 'number', required: true }]),
      workflow('8', 'Not callable', 'order_paid'),
    ]);

    await show({ workflow: '7', inputs: { qty: '{{ order.total }}', gone: 'x' } });

    expect(container.querySelector<HTMLInputElement>('#step-call-input-qty')?.value).toBe('{{ order.total }}');
    expect(container.textContent).toContain('Qty *');
    expect(container.textContent).toContain('dropped on the next change: gone');
  });

  it('says so when the chosen workflow was deleted', async () => {
    vi.mocked(listWorkflows).mockResolvedValue([workflow('7', 'Child', 'called_by')]);

    await show({ workflow: '99', inputs: {} });

    expect(container.textContent).toContain('Workflow deleted');
  });
});
