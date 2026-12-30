import { act } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { createWorkflow } from '@/routes/workflows/api/workflow.api';
import { DescribeWorkflow } from './DescribeWorkflow';
import { ExplainFailure } from './ExplainFailure';
import { draftWorkflow, explainRun, sendMatiFeedback } from './mati.api';

vi.mock('@/components/ui/sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('./mati.api', async (original) => ({
  ...(await original<typeof import('./mati.api')>()),
  explainRun: vi.fn(),
  draftWorkflow: vi.fn(),
  sendMatiFeedback: vi.fn(),
}));
vi.mock('@/routes/workflows/api/workflow.api', async (original) => ({
  ...(await original<typeof import('@/routes/workflows/api/workflow.api')>()),
  createWorkflow: vi.fn(),
}));

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

let container: HTMLDivElement;
let root: Root;

beforeEach(() => {
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
  vi.mocked(sendMatiFeedback).mockResolvedValue({ saved: true });
});

afterEach(() => {
  act(() => root.unmount());
  container.remove();
  vi.clearAllMocks();
});

const render = async (node: React.ReactNode) => {
  const client = new QueryClient({ defaultOptions: { mutations: { retry: false } } });
  await act(async () =>
    root.render(
      <QueryClientProvider client={client}>
        <MemoryRouter>{node}</MemoryRouter>
      </QueryClientProvider>,
    ),
  );
};

const button = (text: string) =>
  [...container.querySelectorAll('button')].find((b) => b.textContent?.includes(text)) as HTMLButtonElement;

const click = async (element: HTMLElement) => {
  await act(async () => {
    element.click();
    await new Promise((resolve) => setTimeout(resolve, 0));
  });
};

describe('ExplainFailure', () => {
  it('shows the reason and what to try, then takes a thumbs up', async () => {
    vi.mocked(explainRun).mockResolvedValue({
      reason: 'The email step had no recipient.',
      fix: ['Add a customer email to the order.'],
      confidence: 'high',
    });
    await render(<ExplainFailure runId="12" />);
    await click(button('Explain this failure'));

    expect(explainRun).toHaveBeenCalledWith('12');
    expect(container.textContent).toContain('The email step had no recipient.');
    expect(container.textContent).toContain('Add a customer email to the order.');

    await click(container.querySelector('button[aria-label="Yes"]') as HTMLButtonElement);
    expect(sendMatiFeedback).toHaveBeenCalledWith({ item: 'MT1', yes: true, note: '', ref: 'run 12' });
    expect(container.textContent).toContain('Thanks, that helps.');
  });

  it('says when Mati is not sure, and offers Try again after an error', async () => {
    vi.mocked(explainRun).mockRejectedValueOnce(new Error('The AI provider’s rate limit was reached.'));
    await render(<ExplainFailure runId="12" />);
    await click(button('Explain this failure'));
    expect(container.textContent).toContain('rate limit');

    vi.mocked(explainRun).mockResolvedValue({ reason: 'Unclear.', fix: [], confidence: 'low' });
    await click(button('Try again'));
    expect(container.textContent).toContain('Mati isn’t sure');
  });
});

describe('DescribeWorkflow', () => {
  const type = async (text: string) => {
    const area = container.querySelector('textarea') as HTMLTextAreaElement;
    const setter = Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype, 'value')!.set!;
    await act(async () => {
      setter.call(area, text);
      area.dispatchEvent(new Event('input', { bubbles: true }));
    });
  };

  it('drafts from the text and opens the draft as a new workflow', async () => {
    const graph = {
      nodes: [
        {
          id: 'trigger',
          kind: 'trigger' as const,
          position: { x: 0, y: 0 },
          data: { block: 'order_created', config: {} },
        },
      ],
      edges: [],
    };
    vi.mocked(draftWorkflow).mockResolvedValue({
      possible: true,
      reason: 'Notes each order.',
      name: 'Note orders',
      graph,
      issues: [],
    });
    vi.mocked(createWorkflow).mockResolvedValue({ id: '7' } as Awaited<ReturnType<typeof createWorkflow>>);
    await render(<DescribeWorkflow onBack={() => {}} />);

    expect(button('Draft it').disabled).toBe(true);
    await type('Note every new order');
    await click(button('Draft it'));

    expect(draftWorkflow).toHaveBeenCalledWith('Note every new order');
    expect(container.textContent).toContain('Note orders');
    expect(container.textContent).toContain('Notes each order.');

    await click(button('Open the draft in the editor'));
    expect(vi.mocked(createWorkflow).mock.calls[0][0]).toEqual({ name: 'Note orders', graph });
  });

  it('shows the reason when the catalog cannot do it, with no draft to open', async () => {
    vi.mocked(draftWorkflow).mockResolvedValue({ possible: false, reason: 'YayMatik has no step that prints labels.' });
    await render(<DescribeWorkflow onBack={() => {}} />);
    await type('Print shipping labels');
    await click(button('Draft it'));

    expect(container.textContent).toContain('no step that prints labels');
    expect(button('Open the draft in the editor')).toBeUndefined();
  });
});
