import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { steps } from '@/routes/workflows/steps';
import { EmailToolsContext, type EmailTools } from '@/routes/workflows/steps/core/fields/emailTools';
import { SmsFooter } from './Footer';

const sendHttpTest = vi.hoisted(() => vi.fn());
vi.mock('../send-http-request/http.api', () => ({ sendHttpTest }));

const sms = steps.send_twilio_sms!;
const from = { value: '+14155550100', label: '+14155550100' };

let root: Root | undefined;
afterEach(() => {
  act(() => root?.unmount());
  document.body.innerHTML = '';
});

/** React's own way to type into a controlled input. */
const type = (input: HTMLInputElement, value: string) => {
  Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!.call(input, value);
  input.dispatchEvent(new Event('input', { bubbles: true }));
};

describe('Send SMS (Twilio)', () => {
  it('texts the customer’s phone by default and needs an account, a number and a message', () => {
    expect(sms.defaults()).toMatchObject({ account: null, from: null, to: '{{ customer.phone }}', message: '' });
    expect(sms.firstIssue(sms.normalize({}))?.field).toBe('account');
    expect(sms.firstIssue(sms.normalize({ account: 7 }))?.field).toBe('from');
    expect(sms.firstIssue(sms.normalize({ account: 7, from, message: 'Hi' }))).toBeNull();
  });

  it('sends the test to the typed number, never the step’s To', async () => {
    sendHttpTest.mockResolvedValue({
      ok: true,
      status: 201,
      reason: '',
      ms: 1,
      body: '',
      fields: [],
      message: '',
      sample: false,
    });
    const tools = {
      input: () => ({
        nodeId: 'n2',
        config: { to: '{{ customer.phone }}', message: 'Hi' },
        graph: { nodes: [], edges: [] },
      }),
    } as unknown as EmailTools;
    const container = document.body.appendChild(document.createElement('div'));
    root = createRoot(container);
    act(() =>
      root!.render(
        <MemoryRouter>
          <EmailToolsContext.Provider value={tools}>
            <SmsFooter />
          </EmailToolsContext.Provider>
        </MemoryRouter>,
      ),
    );
    const send = [...container.querySelectorAll('button')].find((button) => button.textContent === 'Send test')!;
    expect(send.disabled).toBe(true);
    act(() => type(container.querySelector('input')!, ' +447700900123 '));
    act(() => send.click());
    await vi.waitFor(() => expect(container.textContent).toContain('Sent'));
    expect(sendHttpTest.mock.calls[0]![1].config).toEqual({ to: '+447700900123', message: 'Hi' });
  });
});
