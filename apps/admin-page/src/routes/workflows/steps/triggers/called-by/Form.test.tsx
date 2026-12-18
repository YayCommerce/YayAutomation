import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { CalledByForm } from './Form';
import type { CalledByConfig } from './schema';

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

const type = (element: HTMLInputElement, value: string) => {
  const set = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!;
  act(() => {
    set.call(element, value);
    element.dispatchEvent(new Event('input', { bubbles: true }));
  });
};

describe('CalledByForm', () => {
  it('makes the key when the name is left, and keeps it when the name changes', () => {
    const changes: CalledByConfig[] = [];
    act(() => root.render(<CalledByForm config={{ inputs: [] }} onChange={(next) => changes.push(next)} />));

    act(() => (container.querySelector('button:not([aria-label])') as HTMLButtonElement).click());
    const name = container.querySelector<HTMLInputElement>('input[aria-label="Input name"]')!;
    type(name, 'Coupon percent');
    expect(changes.at(-1)!.inputs[0].key).toBe('');

    act(() => name.dispatchEvent(new FocusEvent('focusout', { bubbles: true })));
    expect(changes.at(-1)!.inputs[0].key).toBe('coupon_percent');
    expect(container.textContent).toContain('{{ trigger.coupon_percent }}');

    type(name, 'Coupon %');
    act(() => name.dispatchEvent(new FocusEvent('focusout', { bubbles: true })));
    expect(changes.at(-1)!.inputs[0]).toMatchObject({ key: 'coupon_percent', label: 'Coupon %' });
  });

  it('stops adding at ten inputs', () => {
    const inputs = Array.from({ length: 10 }, (_, i) => ({
      key: `k${i}`,
      label: `K${i}`,
      type: 'text' as const,
      required: false,
      default: '',
    }));
    act(() => root.render(<CalledByForm config={{ inputs }} onChange={vi.fn()} />));

    const add = [...container.querySelectorAll('button')].find((button) => button.textContent === 'Add input');
    expect(add?.disabled).toBe(true);
  });
});
