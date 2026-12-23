import { act } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { deleteTag, listTags, renameTag, TagError } from './api/tags.api';
import TagsPage from './TagsPage';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

vi.mock('./api/tags.api', async (original) => ({
  ...(await original<typeof import('./api/tags.api')>()),
  listTags: vi.fn(),
  renameTag: vi.fn(),
  deleteTag: vi.fn(),
}));

const rows = [
  { key: 'vip', name: 'VIP', customers: 3, orders: 0, usedIn: [{ id: '4', name: 'Order paid → VIP' }] },
  { key: 'fragile', name: 'Fragile', customers: 0, orders: 0, usedIn: [] },
];

const settle = (ms = 0) => act(() => new Promise((done) => setTimeout(done, ms)));
let container: HTMLDivElement;
let root: Root;

beforeEach(() => {
  vi.mocked(listTags).mockReset().mockResolvedValue({ items: rows, hasMore: false });
  vi.mocked(renameTag).mockReset();
  vi.mocked(deleteTag).mockReset();
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
});

afterEach(() => {
  act(() => root.unmount());
  container.remove();
});

const mount = async () => {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  act(() =>
    root.render(
      <QueryClientProvider client={client}>
        <MemoryRouter>
          <TagsPage />
        </MemoryRouter>
      </QueryClientProvider>,
    ),
  );
  // A fixed pause is too short when the whole suite runs at once.
  await vi.waitFor(async () => {
    await settle(10);
    expect(container.querySelector('tbody tr') ?? container.textContent?.includes('No tags yet.')).toBeTruthy();
  });
};

const button = (label: string) =>
  [...document.querySelectorAll('button')].find(
    (each) => each.getAttribute('aria-label') === label || each.textContent === label,
  )!;

describe('TagsPage', () => {
  it('lists each tag with its customers, orders and workflows', async () => {
    await mount();
    const cells = [...container.querySelectorAll('tbody tr')].map((row) =>
      [...row.querySelectorAll('td')].slice(0, 4).map((cell) => cell.textContent),
    );
    expect(cells).toEqual([
      ['VIP', '3', '0', 'Order paid → VIP'],
      ['Fragile', '0', '0', '—'],
    ]);
  });

  it('says when there are no tags yet', async () => {
    vi.mocked(listTags).mockResolvedValue({ items: [], hasMore: false });
    await mount();
    expect(container.textContent).toContain('No tags yet.');
  });

  it('shows the server’s answer when a rename takes a name another tag has', async () => {
    vi.mocked(renameTag).mockRejectedValue(new TagError('A tag with this name exists.', 409));
    await mount();
    act(() => button('Rename VIP').click());
    await settle();
    act(() => button('Save').click());
    await settle(10);
    expect(document.body.textContent).toContain('A tag with this name exists.');
    expect(renameTag).toHaveBeenCalledWith('vip', 'VIP');
  });

  it('names the workflows that use a tag before deleting it', async () => {
    vi.mocked(deleteTag).mockResolvedValue({ deleted: true });
    await mount();
    act(() => button('Delete VIP').click());
    await settle();
    expect(document.body.textContent).toContain('Delete “VIP”?');
    expect(document.body.textContent).toContain('It comes off 3 customers and orders.');
    expect(document.querySelector('[role="alertdialog"] li')?.textContent).toBe('Order paid → VIP');

    const confirm = [...document.querySelectorAll('[role="alertdialog"] button')].find(
      (each) => each.textContent === 'Delete',
    )!;
    act(() => (confirm as HTMLButtonElement).click());
    await settle(10);
    expect(vi.mocked(deleteTag).mock.calls[0]?.[0]).toBe('vip');
  });

  it('says so when a tag no workflow uses is deleted', async () => {
    await mount();
    act(() => button('Delete Fragile').click());
    await settle();
    expect(document.body.textContent).toContain('No workflow uses it.');
  });
});
