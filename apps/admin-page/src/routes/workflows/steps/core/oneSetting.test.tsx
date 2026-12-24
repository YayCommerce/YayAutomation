import { act } from 'react';
import meta from '@test-meta';
import type { StepId } from '@yaymatik/types';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { defineStep } from './defineStep';
import { editorFooter } from './fields/EditorFrame';
import { EditorToolsContext } from './fields/editorTools';

(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

/** An editor with `open_on` (extension-api §5.6): what a design is copied from, then the design, never both. */
describe('a step whose editor has open_on', () => {
  const steps = window.yayMatikMeta.automation.steps as Record<string, unknown>;
  const editor = { field: 'design_id', button: 'Customize design', openOn: 'start_from' };
  const open = vi.fn(async () => ({ url: 'about:blank', sample: { orderId: null, userId: null } }));
  const save = vi.fn();
  const onChange = vi.fn();
  let root: Root;
  let container: HTMLElement;

  beforeEach(() => {
    steps.acme_mail = {
      ...meta.automation.steps.send_email,
      editor,
      fields: [
        { key: 'use_design', type: 'toggle', label: 'Use a design', default: false },
        {
          key: 'start_from',
          type: 'select',
          label: 'Copy design from',
          options: [{ value: 'welcome', label: 'Welcome' }],
          default: '',
          showIf: { field: 'use_design', value: true },
        },
        {
          key: 'design_id',
          type: 'select',
          label: 'Design to send',
          options: [{ value: '7', label: 'Spring' }],
          default: '',
          showIf: { field: 'use_design', value: true },
        },
      ],
    };
  });

  afterEach(() => {
    act(() => root.unmount());
    container.remove();
    delete steps.acme_mail;
    vi.clearAllMocks();
  });

  const show = async (config: Record<string, unknown>) => {
    const id = 'acme_mail' as StepId;
    const { Form } = defineStep({ id, kind: 'action', Footer: editorFooter(id, editor, 'Acme') });
    container = document.body.appendChild(document.createElement('div'));
    root = createRoot(container);
    await act(async () =>
      root.render(
        <EditorToolsContext.Provider value={{ open, save, preview: vi.fn() }}>
          {Form && <Form config={config} onChange={onChange} />}
        </EditorToolsContext.Provider>,
      ),
    );
  };
  const text = () => container.textContent ?? '';
  const button = (name: string) => [...document.querySelectorAll('button')].find((b) => b.textContent === name);

  it('shows neither setting nor a button while the design is off', async () => {
    await show({ use_design: false, design_id: '7' });
    expect(text()).toBe('Use a design');
  });

  it('asks what to copy while there’s no design, or starts blank', async () => {
    await show({ use_design: true });
    expect(text()).toContain('Copy design from');
    expect(text()).not.toContain('Design to send');
    expect(button('Copy from another email')).toBeUndefined();

    await act(async () => button('Start with a blank design')!.click());
    expect(open).toHaveBeenCalledTimes(1);
  });

  it('shows the design and what it was copied from, and goes to copying and back', async () => {
    await show({ use_design: true, design_id: '7', start_from: 'welcome' });
    expect(text()).toContain('Design to send');
    expect(text()).toContain('Copied from: Welcome');
    expect(text()).not.toContain('Copy design from');
    expect(button('Customize design')).toBeDefined();

    await act(async () => button('Copy from another email')!.click());
    expect(text()).toContain('Copy design from');
    expect(text()).not.toContain('Design to send');
    expect(button('Customize design')).toBeUndefined();

    await act(async () => button('Keep the current design')!.click());
    expect(text()).toContain('Design to send');
    expect(open).not.toHaveBeenCalled();
  });

  it('forgets what the last design was copied from when another is chosen by hand', async () => {
    const step = steps.acme_mail as { fields: { key: string; type: string }[] };
    step.fields = step.fields.map((field) => (field.key === 'design_id' ? { ...field, type: 'text' } : field));
    await show({ use_design: true, design_id: '7', start_from: 'welcome' });
    expect(text()).toContain('Copied from: Welcome');

    const input = container.querySelector<HTMLInputElement>('#step-field-design_id')!;
    await act(async () => {
      Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!.call(input, '8');
      input.dispatchEvent(new Event('input', { bubbles: true }));
    });
    expect(onChange).toHaveBeenLastCalledWith({ use_design: true, design_id: '8', start_from: '' });
    expect(text()).not.toContain('Copied from');
  });

  it('puts open_on back when the window closes on the editor’s question, not once it’s answered', async () => {
    await show({ use_design: true, design_id: '7', start_from: 'welcome' });
    const close = async (...changes: Record<string, unknown>[]) => {
      await act(async () => button('Customize design')!.click());
      const frame = document.querySelector('iframe')!;
      for (const change of changes) {
        act(() =>
          window.dispatchEvent(
            new MessageEvent('message', {
              origin: window.location.origin,
              source: frame.contentWindow,
              data: {
                source: 'yaymatik-editor',
                version: 1,
                channel: new URL(frame.src).searchParams.get('yaymatik_channel'),
                type: 'change',
                value: '7',
                dirty: false,
                ...change,
              },
            }),
          ),
        );
      }
      await act(async () => document.querySelector<HTMLButtonElement>('button[aria-label="Close"]')!.click());
      expect(document.querySelector('iframe')).toBeNull();
    };
    await close({ open_on_value: '' }, {});
    expect(save).not.toHaveBeenCalled();
    await close({ open_on_value: '' });
    expect(save).toHaveBeenCalledWith('start_from', '');
  });
});
