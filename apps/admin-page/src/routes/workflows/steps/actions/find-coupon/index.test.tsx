import { act } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { api } from '@/lib/api/api';
import { findCouponStep as step } from '.';
import { plainSummary } from '../../core/marks';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

vi.mock('@/lib/api/api', () => ({ api: { get: vi.fn() } }));

const get = vi.mocked(api.get);
const codes = (...values: string[]) => ({ items: values.map((value) => ({ value, label: value })), hasMore: false });
const settle = (ms = 0) => act(() => new Promise((done) => setTimeout(done, ms)));

let container: HTMLDivElement;
let root: Root;

beforeEach(() => {
  get.mockReset();
  get.mockImplementation(((_url: string, options: { searchParams: URLSearchParams }) => ({
    json: () => Promise.resolve(options.searchParams.has('include[]') ? codes('save10') : codes('save10', 'ship20')),
  })) as never);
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
});

describe('Find coupon', () => {
  it('needs a coupon and names it on the card', () => {
    expect(step.firstError({ coupon: '' })).toBe('Find coupon needs a coupon.');
    expect(step.firstError({ coupon: 'save10' })).toBeNull();
    expect(step.defaults()).toEqual({ coupon: '' });
    expect(plainSummary(step.summary({ coupon: 'save10' }))).toBe('save10');
  });

  it('searches the coupons and stores the one code picked', async () => {
    const onChange = vi.fn();
    const Form = step.Form!;
    act(() =>
      root.render(
        <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
          <Form config={{ coupon: 'save10' }} onChange={onChange} />
        </QueryClientProvider>,
      ),
    );
    await settle(5);
    expect(container.querySelector('label')?.textContent).toBe('Coupon');
    expect(container.textContent).toContain('save10');

    act(() => document.getElementById('step-field-coupon')!.focus());
    for (let i = 0; i < 20 && !document.querySelector('[role="option"]'); i++) await settle(5);
    const option = [...document.querySelectorAll('[role="option"]')].find((o) => o.textContent?.includes('ship20'))!;
    act(() => (option as HTMLElement).click());
    await settle();

    expect(get.mock.calls[0][0]).toBe('search/coupons');
    expect(onChange).toHaveBeenLastCalledWith({ coupon: 'ship20' });
  });
});
