import { expect, it, vi } from 'vitest';

import { steps } from '@/routes/workflows/steps';

const count = (kind: string) => Object.values(steps).filter((step) => step.kind === kind).length;

it('adds 6 triggers and 15 actions to the free edition’s 14 triggers (Interval and Manual among them) and 19 actions, the four Get data and four tag steps and Unsubscribe customer among them', () => {
  expect([count('trigger'), count('action')]).toEqual([20, 34]);
});

it('draws the customer milestones with the icons the pages mock draws', () => {
  const { steps: catalog } = window.yayMatikMeta.automation;
  expect([catalog.customer_order_count_reaches?.icon, catalog.customer_total_spend_reaches?.icon]).toEqual([
    'activity',
    'heart-pulse',
  ]);
});

it('builds no Pro step without a license, so a catalog without them still loads', async () => {
  const { automation } = window.yayMatikMeta;
  const all = automation.steps;
  const pro = [
    'customer_inactive',
    'customer_order_count_reaches',
    'customer_total_spend_reaches',
    'user_logged_in',
    'customer_logged_in',
    'webhook_received',
    'wait_until',
    'send_http_request',
    'send_to_zapier_make',
    'send_slack_message',
    'send_discord_message',
    'send_google_chat_message',
    'send_telegram_message',
    'add_mailchimp_contact',
    'add_mailchimp_tags',
  ];
  automation.steps = Object.fromEntries(Object.entries(all).filter(([id]) => !pro.includes(id)));
  window.yayMatikPro.licensed = false;
  vi.resetModules();
  try {
    const { steps: unlicensed } = await import('./steps');
    expect(unlicensed).toEqual([]);
  } finally {
    automation.steps = all;
    window.yayMatikPro.licensed = true;
  }
});
