import { act } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createRoot, type Root } from 'react-dom/client';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { segmentRoutes } from '../../segments';
import type { SegmentRow, SegmentTemplate } from './segments.query';

const data: { segments: SegmentRow[]; templates: SegmentTemplate[] } = { segments: [], templates: [] };

vi.mock('@/routes/workflows/api/workflow.api', async (original) => ({
  ...(await original<typeof import('@/routes/workflows/api/workflow.api')>()),
  request: vi.fn(async (response: Promise<string>) => {
    const path = await response;
    if (path === 'segments') return data.segments;
    if (path === 'segments/templates') return data.templates;
    if (path === 'segments/preview') return { count: 1, rows: [] };
    throw new Error(`Unexpected ${path}`);
  }),
}));
vi.mock('@/lib/api/api', () => ({
  api: { get: async (path: string) => path, post: async (path: string) => path },
}));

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

async function renderAt(path: string) {
  const router = createMemoryRouter(segmentRoutes, { initialEntries: [path] });
  await act(async () =>
    root.render(
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <RouterProvider router={router} />
      </QueryClientProvider>,
    ),
  );
  await act(() => new Promise((resolve) => setTimeout(resolve, 0)));
  return router;
}

const vip: SegmentTemplate = {
  id: 'vip',
  label: 'VIP',
  description: 'Customers who spent the most with you.',
  plugin: '',
  match: 'all',
  rules: [{ field: 'customer.total_spent', operator: 'greater_than', value: '500', valueType: 'value' }],
};

describe('Segments page', () => {
  it('offers a template or a blank segment when there is none', async () => {
    data.segments = [];
    await renderAt('/segments');
    expect(container.textContent).toContain('Group your customers');
    expect(container.textContent).toContain('Start from a template');
    expect(container.textContent).toContain('Build your own');
  });

  it('lists each segment with its rules in words, who matches and the workflows that use it', async () => {
    data.segments = [{ ...vip, id: 3, name: 'Big spenders', templateId: 'vip', count: 1234, workflows: 2 }];
    await renderAt('/segments');
    const row = container.querySelector('tbody tr')!;
    expect(row.textContent).toContain('Big spenders');
    expect(row.textContent).toContain('500');
    expect(row.textContent).toContain(new Intl.NumberFormat().format(1234));
    expect(row.textContent).toContain('2 workflows');
    expect(container.textContent).toContain('Broadcasts');
  });

  it('shows templates as text cards, a plugin’s under its name, and Use opens the editor filled in', async () => {
    data.templates = [vip, { ...vip, id: 'acme_gold', label: 'Gold members', plugin: 'Acme Rewards' }];
    const router = await renderAt('/segments/templates');
    expect(container.textContent).toContain('WooCommerce');
    expect(container.textContent).toContain('Acme Rewards');
    const use = [...container.querySelectorAll('button')].filter((button) => button.textContent === 'Use')[1];
    await act(async () => use.click());
    await act(() => new Promise((resolve) => setTimeout(resolve, 0)));
    expect(router.state.location.search).toBe('?template=acme_gold');
    expect(container.querySelector<HTMLInputElement>('#segment-name')?.value).toBe('Gold members');
    expect(container.textContent).toContain('Customers and guests where');
    expect(container.textContent).not.toContain('Add group');
  });
});
