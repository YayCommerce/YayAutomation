import { act } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { api } from '@/lib/api/api';
import { stepOf } from '../..';
import { FeedbackContext } from './feedback';
import { TagSelect } from './TagSelect';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

vi.mock('@/lib/api/api', () => ({ api: { get: vi.fn(), post: vi.fn() } }));

type Item = { value: string; label: string };
const get = vi.mocked(api.get);
const post = vi.mocked(api.post);

/** Search pages by term; `include[]` reads `known`. */
function server(rows: Item[], known: Item[] = rows) {
  get.mockImplementation(((_url: string, options: { searchParams: URLSearchParams }) => ({
    json: () => {
      const include = options.searchParams.getAll('include[]');
      const term = (options.searchParams.get('term') ?? '').toLowerCase();
      const items = include.length
        ? known.filter((row) => include.includes(row.value))
        : rows.filter((row) => row.label.toLowerCase().includes(term));
      return Promise.resolve({ items, hasMore: false });
    },
  })) as never);
}

const settle = (ms = 0) => act(() => new Promise((done) => setTimeout(done, ms)));
let container: HTMLDivElement;
let root: Root;

beforeEach(() => {
  get.mockReset();
  post.mockReset();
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

const mount = async (value: { key: string; name: string }, onChange = vi.fn()) => {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  act(() =>
    root.render(
      <QueryClientProvider client={client}>
        <TagSelect id="t" value={value} onChange={onChange} invalid={false} />
      </QueryClientProvider>,
    ),
  );
  await settle(10);
  return onChange;
};

const type = async (text: string) => {
  const input = document.getElementById('t') as HTMLInputElement;
  act(() => input.focus());
  const setter = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!;
  act(() => {
    setter.call(input, text);
    input.dispatchEvent(new Event('input', { bubbles: true }));
  });
  await settle(300);
  await settle(20);
};

const input = () => document.getElementById('t') as HTMLInputElement;
const chip = () => remove()?.parentElement?.textContent;
const remove = () => document.querySelector<HTMLButtonElement>('button[aria-label="Remove tag"]');

const row = (text: string) =>
  [...document.querySelectorAll<HTMLElement>('[cmdk-item]')].find((item) => item.textContent?.includes(text));

describe('TagSelect', () => {
  it('picks a listed tag by its key and name', async () => {
    server([{ value: 'vip', label: 'VIP' }]);
    const onChange = await mount({ key: '', name: '' });
    await type('vi');

    act(() => row('VIP')!.click());
    expect(onChange).toHaveBeenCalledWith({ key: 'vip', name: 'VIP' });
    expect(post).not.toHaveBeenCalled();
  });

  it('offers to create a typed name the list lacks, and stores the key the server made', async () => {
    server([{ value: 'vip', label: 'VIP' }]);
    post.mockReturnValue({ json: () => Promise.resolve({ key: 'rush-order', name: 'Rush order' }) } as never);
    const onChange = await mount({ key: '', name: '' });
    await type('  Rush   order ');

    expect(row('VIP')).toBeUndefined();
    act(() => row('Create “Rush order”')!.click());
    await settle(20);
    expect(post).toHaveBeenCalledWith('tags', { json: { name: 'Rush order' } });
    expect(onChange).toHaveBeenCalledWith({ key: 'rush-order', name: 'Rush order' });
  });

  it('offers no create row for a name the list shows in another case', async () => {
    server([{ value: 'vip', label: 'VIP' }]);
    await mount({ key: '', name: '' });
    await type('vip');

    expect(row('Create')).toBeUndefined();
    expect(row('VIP')).toBeDefined();
  });

  it('reads a saved key by its current name, and a deleted one by its saved name', async () => {
    server([], [{ value: 'vip', label: 'Gold' }]);
    await mount({ key: 'vip', name: 'VIP' });
    expect(chip()).toBe('Gold');

    act(() => root.unmount());
    root = createRoot(container);
    server([], []);
    await mount({ key: 'vip', name: 'VIP' });
    expect(chip()).toBe('VIP (deleted)');
    expect(input().placeholder).toBe('Search or create a tag');
  });

  it('shows the chosen tag as a chip whose × clears it and focuses the field', async () => {
    server([], [{ value: 'vip', label: 'VIP' }]);
    const onChange = await mount({ key: 'vip', name: 'VIP' });
    expect(chip()).toBe('VIP');

    act(() => remove()!.click());
    expect(onChange).toHaveBeenCalledWith({ key: '', name: '' });
    expect(document.activeElement).toBe(input());
  });

  it('clears the chosen tag with Backspace in an empty field, not while text is typed', async () => {
    server([{ value: 'vip', label: 'VIP' }]);
    const onChange = await mount({ key: 'vip', name: 'VIP' });
    await type('v');
    act(() => void input().dispatchEvent(new KeyboardEvent('keydown', { key: 'Backspace', bubbles: true })));
    expect(onChange).not.toHaveBeenCalled();

    await type('');
    act(() => void input().dispatchEvent(new KeyboardEvent('keydown', { key: 'Backspace', bubbles: true })));
    expect(onChange).toHaveBeenCalledWith({ key: '', name: '' });
  });

  it('marks the chosen tag in the list with a check, selected when the list opens', async () => {
    server([
      { value: 'gold', label: 'Gold' },
      { value: 'vip', label: 'VIP' },
    ]);
    await mount({ key: 'vip', name: 'VIP' });
    act(() => input().focus());
    await settle(20);

    expect(row('VIP')!.getAttribute('aria-selected')).toBe('true');
    expect(row('VIP')!.querySelector('svg.lucide-check')?.classList.contains('invisible')).toBe(false);
    expect(row('Gold')!.getAttribute('aria-selected')).toBe('false');
    expect(row('Gold')!.querySelector('svg.lucide-check')?.classList.contains('invisible')).toBe(true);
  });
});

describe('tag steps', () => {
  const step = (block: string) => stepOf({ block, config: {} } as never)!;
  const issue = (config: Record<string, unknown>) => step('add_customer_tag').firstError(config);

  it('need a tag key PHP accepts and a name of up to 100 characters', () => {
    expect(issue({ tag: '', name: '' })).toBe('Add customer tag needs a tag.');
    expect(issue({ tag: 'VIP', name: 'VIP' })).toBe('Choose a tag.');
    expect(issue({ tag: 'vip', name: 'x'.repeat(101) })).toBe('A tag name can have up to 100 characters.');
    expect(issue({ tag: 'vip', name: 'VIP' })).toBeNull();
  });

  it('let the trigger leave the tag empty for any tag', () => {
    const trigger = step('customer_tag_added');
    expect(trigger.firstError({ tag: '', name: '' })).toBeNull();
    expect(trigger.firstError({ tag: 'Not a key', name: '' })).toBe('Choose a tag.');
    expect(trigger.summary({ tag: '', name: '' })).toContain('Any tag');
    expect(trigger.summary({ tag: 'vip', name: 'VIP' })).toContain('VIP');
  });

  /** The step's form, quiet as a step filled in for the first time. */
  const form = async (block: string, config: Record<string, unknown>) => {
    server([], [{ value: 'vip', label: 'VIP' }]);
    const Form = step(block).Form!;
    const onChange = vi.fn();
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    act(() =>
      root.render(
        <QueryClientProvider client={client}>
          <FeedbackContext.Provider value="none">
            <Form config={config} onChange={onChange} />
          </FeedbackContext.Provider>
        </QueryClientProvider>,
      ),
    );
    await settle(10);
    return onChange;
  };

  it('say an action needs a tag once its tag is cleared, and block Update', async () => {
    const onChange = await form('add_customer_tag', { tag: 'vip', name: 'VIP' });
    expect(document.body.textContent).not.toContain('needs a tag');

    act(() => remove()!.click());
    expect(document.body.textContent).toContain('Add customer tag needs a tag.');
    expect(issue(onChange.mock.lastCall![0])).toBe('Add customer tag needs a tag.');
  });

  it('ask the trigger set to “Only this tag.” to choose one once cleared; “Any tag.” saves', async () => {
    const trigger = step('customer_tag_added');
    const onChange = await form('customer_tag_added', { tag: 'vip', name: 'VIP' });
    act(() => remove()!.click());
    expect(document.body.textContent).toContain('Only this tag.');
    expect(document.body.textContent).toContain('Choose a tag.');
    expect(trigger.firstError(onChange.mock.lastCall![0])).toBe('Choose a tag.');

    const anyTag = [...document.querySelectorAll('button')].find((each) => each.textContent === 'Any tag')!;
    act(() => anyTag.click());
    expect(document.body.textContent).toContain('Any tag.');
    expect(document.body.textContent).not.toContain('Choose a tag.');
    expect(trigger.firstError(onChange.mock.lastCall![0])).toBeNull();
  });

  it('are the four tag actions, each with its own form', () => {
    const ids = ['add_customer_tag', 'remove_customer_tag', 'add_order_tag', 'remove_order_tag'];
    expect(ids.map((id) => !!step(id).Form)).toEqual([true, true, true, true]);
  });
});
