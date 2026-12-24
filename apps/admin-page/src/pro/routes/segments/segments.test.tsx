import { act } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createRoot, type Root } from 'react-dom/client';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { segmentRoutes } from '../../segments';
import type { Broadcast, BroadcastRow } from './broadcasts/broadcasts.query';
import type { SegmentRow, SegmentTemplate } from './segments.query';

const data: {
  segments: SegmentRow[];
  templates: SegmentTemplate[];
  broadcasts: BroadcastRow[];
  broadcast?: Broadcast;
} = {
  segments: [],
  templates: [],
  broadcasts: [],
};

vi.mock('@/routes/workflows/api/workflow.api', async (original) => ({
  ...(await original<typeof import('@/routes/workflows/api/workflow.api')>()),
  request: vi.fn(async (response: Promise<string>) => {
    const path = await response;
    if (path === 'segments') return data.segments;
    if (path === 'segments/templates') return data.templates;
    if (path === 'segments/preview') return { count: 1, rows: [] };
    if (/^segments\/\d+\/count$/.test(path)) return { count: 4321 };
    if (path === 'broadcasts') return data.broadcasts;
    if (path.startsWith('broadcasts/audience')) return { total: 5000, unsubscribed: 1020 };
    if (path.startsWith('broadcasts/')) return data.broadcast;
    throw new Error(`Unexpected ${path}`);
  }),
}));
vi.mock('@/lib/api/api', () => ({
  api: {
    get: async (path: string, options?: { searchParams?: Record<string, unknown> }) =>
      options?.searchParams ? `${path}?${new URLSearchParams(options.searchParams as Record<string, string>)}` : path,
    post: async (path: string) => path,
  },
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

  it('lists each segment with its rules in words, who matches and the workflows and broadcasts that use it', async () => {
    data.segments = [
      { ...vip, id: 3, name: 'Big spenders', templateId: 'vip', count: 1234, workflows: 2, broadcasts: 1 },
    ];
    await renderAt('/segments');
    const row = container.querySelector('tbody tr')!;
    expect(row.textContent).toContain('Big spenders');
    expect(row.textContent).toContain('500');
    expect(row.textContent).toContain(new Intl.NumberFormat().format(1234));
    expect(row.textContent).toContain('2 workflows');
    expect(row.textContent).toContain('1 broadcast');
    expect(container.textContent).toContain('Broadcasts');
  });

  it('on a slow store, says why and counts each segment on its own', async () => {
    data.segments = [
      { ...vip, id: 3, name: 'Big spenders', templateId: 'vip', count: null, workflows: 0, broadcasts: 0 },
    ];
    window.yayMatikPro.segmentsSlow = 'Your store has a lot of orders, so segment counts can take a moment to show.';
    try {
      await renderAt('/segments');
      expect(container.querySelector('[role="alert"]')?.textContent).toContain('a lot of orders');
      await vi.waitFor(() =>
        expect(container.querySelector('tbody tr')!.textContent).toContain(new Intl.NumberFormat().format(4321)),
      );
    } finally {
      window.yayMatikPro.segmentsSlow = null;
    }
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

  const report = {
    total: 4,
    done: 2,
    sent: 1,
    failed: 1,
    skipped: 0,
    unsubscribed: 0,
    startedAt: '2026-12-10T08:30:00+00:00',
    finishedAt: null,
    finished: false,
    error: null,
  };

  it('lists broadcasts on their tab, a sending one with how far it is', async () => {
    data.segments = [{ ...vip, id: 3, name: 'VIP', templateId: 'vip', count: 4, workflows: 0, broadcasts: 1 }];
    data.broadcasts = [
      {
        id: 7,
        subject: 'Winter sale',
        segmentId: 3,
        segment: 'VIP',
        status: 'sending',
        date: report.startedAt,
        report,
      },
      { id: 8, subject: 'Spring', segmentId: 3, segment: 'VIP', status: 'draft', date: report.startedAt, report: null },
    ];
    await renderAt('/segments?tab=broadcasts');
    const rows = [...container.querySelectorAll('tbody tr')];
    expect(rows[0].textContent).toContain('Winter sale');
    expect(rows[0].textContent).toContain('Sending 50%');
    expect(rows[1].textContent).toContain('Draft');
    expect(container.textContent).toContain('New broadcast');
  });

  it('opens a broadcast that started sending as its report, never the form, with who failed and why', async () => {
    data.broadcast = {
      id: 7,
      segmentId: 3,
      segment: 'VIP',
      email: { subject: 'Winter sale', preheader: '', heading: '', message: '<p>Hi</p>' },
      sendAt: null,
      status: 'sending',
      date: report.startedAt,
      report: { ...report, failures: [{ email: 'typo@gmial.test', reason: 'Domain not found', at: report.startedAt }] },
    };
    await renderAt('/segments/broadcasts/7');
    expect(container.textContent).toContain('2 of 4 · in progress');
    expect(container.textContent).toContain('typo@gmial.test');
    expect(container.textContent).toContain('Domain not found');
    expect(container.querySelector('#bc-subject')).toBeNull();
  });

  it('opens a draft in the composer with who will get it', async () => {
    data.segments = [{ ...vip, id: 3, name: 'VIP', templateId: 'vip', count: 5000, workflows: 0, broadcasts: 1 }];
    data.broadcast = {
      id: 8,
      segmentId: 3,
      segment: 'VIP',
      email: { subject: 'Spring', preheader: '', heading: '', message: '<p>Hi</p>' },
      sendAt: null,
      status: 'draft',
      date: report.startedAt,
      report: null,
    };
    await renderAt('/segments/broadcasts/8');
    await act(() => new Promise((resolve) => setTimeout(resolve, 0)));
    expect(container.querySelector<HTMLInputElement>('#bc-subject')?.value).toBe('Spring');
    expect(container.textContent).toContain(
      `${new Intl.NumberFormat().format(3980)} of ${new Intl.NumberFormat().format(5000)} will get it`,
    );
    expect(container.textContent).toContain('Send to');
  });
});
