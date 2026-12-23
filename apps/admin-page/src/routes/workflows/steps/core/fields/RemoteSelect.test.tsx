import { act } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';

import type { StepFieldMeta } from '@/types/localize';
import { api } from '@/lib/api/api';
import { schemaFromFields } from './catalogSchema';
import { StepForm } from './StepForm';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

vi.mock('@/lib/api/api', () => ({ api: { get: vi.fn() } }));

const fields: StepFieldMeta[] = [
  { key: 'account', type: 'account', label: 'Connection', app: 'list_app', required: true, default: null },
  { key: 'channel', type: 'select', label: 'Channel', remote: 'channels', options: [], required: true, default: null },
];

const channels = [
  { value: 'C1', label: '#orders', hint: '12 members' },
  { value: 'C2', label: '#sales', hint: '' },
];

let container: HTMLDivElement;
let root: Root;
let calls: { url: string; searchParams?: Record<string, unknown> }[];

beforeEach(() => {
  calls = [];
  vi.mocked(api.get).mockImplementation(((url: string, options?: { searchParams?: Record<string, unknown> }) => {
    calls.push({ url, searchParams: options?.searchParams });
    const body = url === 'accounts' ? [{ id: 7, app: 'list_app', label: 'Acme workspace', status: 'ok' }] : channels;
    return { json: () => Promise.resolve(body) };
  }) as never);
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
});

afterEach(() => {
  act(() => root.unmount());
  container.remove();
});

async function render(config: Record<string, unknown>) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  act(() =>
    root.render(
      <QueryClientProvider client={client}>
        <StepForm fields={fields} schema={schemaFromFields(fields, 'Send')} config={config} onChange={vi.fn()} />
      </QueryClientProvider>,
    ),
  );
  await act(() => new Promise((done) => setTimeout(done, 5)));
}

const trigger = () => container.querySelector<HTMLButtonElement>('#step-field-channel')!;
const listCalls = () => calls.filter((call) => call.url.startsWith('remote-lists/'));

it('reads the list with the step’s account and shows the saved item by its name', async () => {
  await render({ account: 7, channel: { value: 'C1', label: '#orders' } });

  expect(listCalls()).toEqual([{ url: 'remote-lists/list_app/channels', searchParams: { account: 7 } }]);
  expect(trigger().textContent).toContain('#orders');
  expect(container.textContent).not.toContain('no longer in the list');
});

it('keeps an item gone from the service by its saved name, with a warning', async () => {
  await render({ account: 7, channel: { value: 'C_OLD', label: '#old-orders' } });

  expect(trigger().textContent).toContain('#old-orders');
  expect(container.textContent).toContain('#old-orders is no longer in the list. Choose another one.');
});

it('asks for a connection first, and Refresh skips the cache', async () => {
  await render({ account: null, channel: null });
  expect(trigger().disabled).toBe(true);
  expect(trigger().textContent).toContain('Choose a connection first');
  expect(listCalls()).toEqual([]);

  await render({ account: 7, channel: null });
  const refresh = [...container.querySelectorAll('button')].find((button) => button.textContent?.includes('Refresh'))!;
  await act(async () => refresh.click());
  await act(() => new Promise((done) => setTimeout(done, 5)));

  expect(listCalls().at(-1)?.searchParams).toEqual({ account: 7, refresh: 1 });
});

it('clears the picked item when the account changes', async () => {
  vi.mocked(api.get).mockImplementation(((url: string) => {
    const body =
      url === 'accounts'
        ? [
            { id: 7, app: 'list_app', label: 'Acme workspace', status: 'ok' },
            { id: 8, app: 'list_app', label: 'Other workspace', status: 'ok' },
          ]
        : channels;
    return { json: () => Promise.resolve(body) };
  }) as never);
  const onChange = vi.fn();
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  act(() =>
    root.render(
      <QueryClientProvider client={client}>
        <StepForm
          fields={fields}
          schema={schemaFromFields(fields, 'Send')}
          config={{ account: 7, channel: { value: 'C1', label: '#orders' } }}
          onChange={onChange}
        />
      </QueryClientProvider>,
    ),
  );
  await act(() => new Promise((done) => setTimeout(done, 5)));

  // Radix Select calls these, which jsdom lacks.
  Object.assign(Element.prototype, {
    hasPointerCapture: () => false,
    releasePointerCapture: () => {},
    scrollIntoView: () => {},
  });
  const account = container.querySelector<HTMLButtonElement>('#step-field-account')!;
  act(() => {
    account.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true, button: 0, pointerType: 'mouse' }));
  });
  await act(() => new Promise((done) => setTimeout(done, 5)));
  const other = [...document.querySelectorAll('[role="option"]')].find((o) => o.textContent === 'Other workspace')!;
  act(() => {
    other.dispatchEvent(new PointerEvent('pointerup', { bubbles: true, button: 0, pointerType: 'mouse' }));
    (other as HTMLElement).click();
  });
  await act(() => new Promise((done) => setTimeout(done, 5)));

  expect(onChange).toHaveBeenLastCalledWith({ account: 8, channel: null });
});
