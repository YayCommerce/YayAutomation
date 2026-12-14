import { act } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { api } from '@/lib/api/api';
import { TooltipProvider } from '@/components/ui/tooltip';
import { getCouponsStep, getCustomersStep, getOrdersStep, getProductsStep } from '.';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

vi.mock('@/lib/api/api', () => ({ api: { get: vi.fn(), post: vi.fn() } }));

let container: HTMLDivElement;
let root: Root;

beforeEach(() => {
  vi.useFakeTimers();
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
});

afterEach(() => {
  act(() => root.unmount());
  container.remove();
  vi.useRealTimers();
  vi.mocked(api.post).mockReset();
});

const settle = () => act(() => vi.advanceTimersByTimeAsync(500));

const mount = async (step: typeof getOrdersStep, config: Record<string, unknown>) => {
  const Form = step.Form!;
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  act(() =>
    root.render(
      <QueryClientProvider client={client}>
        <TooltipProvider>
          <Form config={step.normalize(config)} onChange={vi.fn()} />
        </TooltipProvider>
      </QueryClientProvider>,
    ),
  );
  await settle();
};

const answer = (body: object) =>
  vi.mocked(api.post).mockImplementation((() => ({ json: () => Promise.resolve(body) })) as never);

describe('the Get orders form', () => {
  it('shows the first rows and how many the filters find, asking the server with the unsaved settings', async () => {
    answer({
      count: 12,
      rows: [
        { id: 30, label: '#30 · Jane Doe' },
        { id: 20, label: '#20' },
      ],
    });
    await mount(getOrdersStep, {
      rules: [{ field: 'order.total', operator: 'greater_than', value: '5', valueType: 'value' }],
    });

    expect(container.textContent).toContain('Found 12 orders now');
    expect(container.textContent).toContain('#30 · Jane Doe');
    expect(api.post).toHaveBeenCalledWith('query/preview', {
      json: {
        step: 'get_orders',
        config: {
          match: 'all',
          rules: [{ field: 'order.total', operator: 'greater_than', value: '5', valueType: 'value' }],
          sort: 'desc',
        },
      },
    });
  });

  it.each([
    [getProductsStep, 'get_products', 'product.price'],
    [getCouponsStep, 'get_coupons', 'coupon.amount'],
  ])('asks for a rule on a list-only entity (%#)', async (step, id, field) => {
    answer({ count: 2, rows: [] });
    await mount(step, { rules: [{ field, operator: 'greater_than', value: '10', valueType: 'value' }] });

    expect(container.textContent).toContain('Found 2');
    expect(api.post).toHaveBeenCalledWith(
      'query/preview',
      expect.objectContaining({ json: expect.objectContaining({ step: id }) }),
    );
  });

  it('says 1,000+ past the cap', async () => {
    answer({ count: 1001, rows: [] });
    await mount(getOrdersStep, {});

    expect(container.textContent).toContain('Found 1,000+ orders now');
  });

  it('asks nothing for filters that are not complete, and says nothing of them', async () => {
    answer({ count: 3, rows: [] });
    await mount(getOrdersStep, {
      rules: [{ field: 'order.total', operator: 'greater_than', value: '', valueType: 'value' }],
    });

    expect(api.post).not.toHaveBeenCalled();
    expect(container.textContent).not.toContain('Found');
  });

  it('shows what the server refused', async () => {
    vi.mocked(api.post).mockImplementation((() => ({
      json: () => Promise.reject(new Error('Pick another field.')),
    })) as never);
    await mount(getOrdersStep, {});

    expect(container.textContent).toContain('Pick another field.');
  });

  it('says that no filter finds every one', async () => {
    answer({ count: 3, rows: [] });
    await mount(getCustomersStep, {});

    expect(container.textContent).toContain('With no filters, every one is found.');
    expect(container.textContent).toContain('Found 3 customers now');
  });

  it('offers no trigger or step data to filter on, only the entity’s queryable fields', async () => {
    answer({ count: 0, rows: [] });
    await mount(getOrdersStep, {});
    const add = [...container.querySelectorAll('button')].find((button) => button.textContent === 'Add rule');
    await act(async () => add?.click());
    await settle();

    const picker = document.body.textContent ?? '';
    expect(picker).toContain('Order');
    expect(picker).not.toContain('Customer');
    expect(picker).not.toContain('Loop item');
  });
});
