import { act } from 'react';
import meta from '@test-meta';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { StepPicker } from './StepPicker';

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

describe('StepPicker', () => {
  it('lists WooCommerce triggers under Order, Carts, Customers, Reviews, then Products', () => {
    act(() => root.render(<StepPicker kind="trigger" onPick={vi.fn()} />));
    const woo = [...container.querySelectorAll('button')].find((button) =>
      button.textContent?.includes('WooCommerce'),
    )!;
    act(() => woo.click());

    const headings = [...container.querySelectorAll('h3')].map((heading) => heading.textContent);
    expect(headings).toEqual(['Order', 'Carts', 'Customers', 'Reviews', 'Products']);
    const reviews = container.querySelectorAll('section')[3];
    expect(reviews.textContent).toContain('Review posted');
    expect(reviews.textContent).toContain('A product review is approved');
    const products = container.querySelectorAll('section')[4];
    expect([...products.querySelectorAll('button')].map((button) => button.textContent)).toEqual([
      expect.stringContaining('Low stock'),
      expect.stringContaining('Out of stock'),
      expect.stringContaining('Back in stock'),
    ]);
  });

  it('lists Interval under Schedule and Workflow run failed under Flow', () => {
    act(() => root.render(<StepPicker kind="trigger" onPick={vi.fn()} />));
    const yaymatik = [...container.querySelectorAll('button')].find((button) =>
      button.textContent?.includes('YayMatik'),
    )!;
    act(() => yaymatik.click());
    expect([...container.querySelectorAll('h3')].map((heading) => heading.textContent)).toEqual(['Schedule', 'Flow']);
    expect(container.textContent).toContain('Interval');
    expect(container.textContent).toContain('Workflow run failed');
  });

  it('dims what needs an order when the trigger gives none', () => {
    act(() => root.render(<StepPicker kind="action" available={['site']} onPick={vi.fn()} />));
    const woo = [...container.querySelectorAll('button')].find((button) =>
      button.textContent?.includes('WooCommerce'),
    )!;
    act(() => woo.click());
    const row = (label: string) =>
      [...container.querySelectorAll('button')].find((button) => button.textContent?.includes(label))!;
    expect(row('Add order note').disabled).toBe(true);
    expect(row('Send internal email').disabled).toBe(false);
  });

  it('un-dims order steps inside a loop over orders', () => {
    act(() => root.render(<StepPicker kind="action" available={['site', 'order', 'customer']} onPick={vi.fn()} />));
    const woo = [...container.querySelectorAll('button')].find((button) =>
      button.textContent?.includes('WooCommerce'),
    )!;
    act(() => woo.click());
    const row = (label: string) =>
      [...container.querySelectorAll('button')].find((button) => button.textContent?.includes(label))!;
    expect(row('Add order note').disabled).toBe(false);
  });

  it('offers Set variable and Stop among the actions', () => {
    act(() => root.render(<StepPicker kind="action" onPick={vi.fn()} />));
    const yaymatik = [...container.querySelectorAll('button')].find((button) =>
      button.textContent?.includes('YayMatik'),
    );
    if (yaymatik) act(() => yaymatik.click());

    expect(container.textContent).toContain('Set variable');
    expect(container.textContent).toContain('Stop');
  });

  it('dims Stop when steps follow, and offers it when none do', () => {
    const onPick = vi.fn();
    const stopRow = () => {
      const yaymatik = [...container.querySelectorAll('button')].find((button) =>
        button.textContent?.includes('YayMatik'),
      )!;
      act(() => yaymatik.click());
      return [...container.querySelectorAll('button')].find(
        (button) => button.textContent?.startsWith('Stop') && !button.textContent.startsWith('Stop waiting'),
      )!;
    };

    act(() => root.render(<StepPicker kind="action" hasNext onPick={onPick} />));
    expect(stopRow().disabled).toBe(true);

    act(() => root.render(<StepPicker key="none" kind="action" onPick={onPick} />));
    const stop = stopRow();
    expect(stop.disabled).toBe(false);
    act(() => stop.click());
    expect(onPick).toHaveBeenCalledWith('stop');
  });

  it("heads another plugin's steps with the category labels PHP sends", async () => {
    vi.resetModules();
    const automation = meta.automation;
    window.yayMatikMeta = {
      ...meta,
      automation: {
        ...automation,
        categories: { ...automation.categories, acme_rewards: 'Rewards' },
        plugins: [...automation.plugins, { id: 'acme', label: 'Acme', description: '', active: true, logo: '' }],
        steps: {
          ...automation.steps,
          acme_add_points: {
            kind: 'action',
            plugin: 'acme',
            category: 'acme_rewards',
            requires: [],
            label: 'Add reward points',
            description: 'Gives the customer reward points.',
            icon: '',
            summary: '',
            onError: 'stop',
            fields: [],
            outputs: [],
          },
        },
      },
    } as unknown as Window['yayMatikMeta'];
    try {
      const { StepPicker: Picker } = await import('./StepPicker');
      act(() => root.render(<Picker kind="action" onPick={vi.fn()} />));
      const acme = [...container.querySelectorAll('button')].find((button) => button.textContent?.includes('Acme'))!;
      act(() => acme.click());

      expect([...container.querySelectorAll('h3')].map((heading) => heading.textContent)).toEqual(['Rewards']);
      expect(container.textContent).toContain('Add reward points');
    } finally {
      window.yayMatikMeta = meta as unknown as Window['yayMatikMeta'];
    }
  });
});
