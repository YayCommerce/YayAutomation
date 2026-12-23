import { act, useState } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, expect, it } from 'vitest';

import { SecretField } from './widgets';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

const URL = 'https://hooks.slack.com/services/T0/B0/abcdXk2z';

let container: HTMLDivElement;
let root: Root;
let values: string[];

beforeEach(() => {
  values = [];
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
});

afterEach(() => {
  act(() => root.unmount());
  container.remove();
});

function Harness({ initial }: { initial: string }) {
  const [value, setValue] = useState(initial);
  return (
    <SecretField
      id="url"
      label="Webhook URL"
      value={value}
      onChange={(next) => {
        values.push(next);
        setValue(next);
      }}
      onBlur={() => {}}
      invalid={false}
      errors={[]}
    />
  );
}

const type = (input: HTMLInputElement, text: string) =>
  act(() => {
    Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!.call(input, text);
    input.dispatchEvent(new Event('input', { bubbles: true }));
  });

it('shows a saved secret as its last 4 characters until Change, and keeps it while nothing is typed', () => {
  act(() => root.render(<Harness initial={URL} />));
  expect(container.textContent).toContain('•••• Xk2z');
  expect(container.textContent).not.toContain('hooks.slack.com');

  act(() => container.querySelector('button')!.click());
  const input = container.querySelector('input')!;
  expect(input.value).toBe('');
  expect(document.activeElement).toBe(input);

  type(input, 'https://x.test/new');
  type(input, '');
  expect(values).toEqual(['https://x.test/new', URL]);

  act(() => input.blur());
  expect(container.textContent).toContain('•••• Xk2z');
});

it('hides a new value once the input is left, and falls back to it from then on', () => {
  act(() => root.render(<Harness initial={URL} />));
  act(() => container.querySelector('button')!.click());
  const input = container.querySelector('input')!;
  type(input, 'https://x.test/hook/newZ9y8');
  act(() => input.blur());
  expect(container.textContent).toContain('•••• Z9y8');

  act(() => container.querySelector('button')!.click());
  type(container.querySelector('input')!, 'a');
  type(container.querySelector('input')!, '');
  expect(values.at(-1)).toBe('https://x.test/hook/newZ9y8');
});

it('is a plain input while empty, also once something is typed', () => {
  act(() => root.render(<Harness initial="" />));
  type(container.querySelector('input')!, 'https://x.test/hook');
  expect(container.querySelector('input')!.value).toBe('https://x.test/hook');
});

it('shows a secret the server sent sealed by its shown part, and keeps the sealed value', () => {
  const sealed = 'sealed:QUJDREVGR0g=|hooks.slack.com/•••• Xk2z';
  act(() => root.render(<Harness initial={sealed} />));
  expect(container.textContent).toContain('hooks.slack.com/•••• Xk2z');
  expect(container.textContent).not.toContain('QUJD');
  act(() => container.querySelector('button')!.click());
  type(container.querySelector('input')!, 'a');
  type(container.querySelector('input')!, '');
  expect(values.at(-1)).toBe(sealed);
});
