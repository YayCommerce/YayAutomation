import { act } from 'react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { TooltipProvider } from '@/components/ui/tooltip';
import { PathStepsContext } from '../../core/fields/paths';
import { SwitchForm } from './Form';
import type { SwitchConfig } from './schema';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

vi.mock('@/lib/api/api', () => ({ api: { get: vi.fn() } }));

const rule = { field: 'order.total', operator: 'greater_than', value: '1', valueType: 'value' as const };
const config = (): SwitchConfig => ({
  cases: [
    { id: 'vip', label: 'VIP', match: 'all', rules: [rule] },
    { id: 'big', label: '', match: 'all', rules: [rule] },
  ],
});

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

const mount = (onChange: (config: SwitchConfig) => void, stepsUnder: (handle: string) => number = () => 0) =>
  act(() =>
    root.render(
      <QueryClientProvider client={new QueryClient()}>
        <TooltipProvider>
          <PathStepsContext.Provider value={stepsUnder}>
            <SwitchForm config={config()} onChange={onChange} />
          </PathStepsContext.Provider>
        </TooltipProvider>
      </QueryClientProvider>,
    ),
  );

const click = (label: string, index = 0) =>
  act(() =>
    (document.querySelectorAll<HTMLButtonElement>(`button[aria-label="${label}"]`)[index] as HTMLElement).click(),
  );

describe('SwitchForm', () => {
  it('moves a case with its id, so its path keeps its steps', () => {
    const onChange = vi.fn();
    mount(onChange);
    click('Move down');
    expect(onChange.mock.lastCall![0].cases.map((item: { id: string }) => item.id)).toEqual(['big', 'vip']);
  });

  it('deletes a case at once when nothing hangs under it', () => {
    const onChange = vi.fn();
    mount(onChange);
    click('Delete case', 1);
    expect(onChange.mock.lastCall![0].cases.map((item: { id: string }) => item.id)).toEqual(['vip']);
  });

  it('asks first when steps hang under the case', () => {
    const onChange = vi.fn();
    mount(onChange, (handle) => (handle === 'vip' ? 2 : 0));
    click('Delete case', 0);
    expect(onChange).not.toHaveBeenCalled();
    expect(document.body.textContent).toContain('The 2 steps on this path will be unlinked.');
    act(() => [...document.querySelectorAll('button')].find((b) => b.textContent === 'Delete')!.click());
    expect(onChange.mock.lastCall![0].cases.map((item: { id: string }) => item.id)).toEqual(['big']);
  });
});
