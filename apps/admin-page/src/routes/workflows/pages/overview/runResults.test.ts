import type { RunDetail, WorkflowGraph } from '@yaymatik/types';
import { describe, expect, it } from 'vitest';

import { retryNote, stepResult } from './runResults';

type Row = RunDetail['steps'][number];

const row = (over: Partial<Row>): Row => ({
  id: '1',
  runId: '9',
  stepId: 'n1',
  iteration: 0,
  status: 'completed',
  input: {},
  output: {},
  error: null,
  handle: null,
  attempt: 1,
  startedAt: '2026-10-09T15:00:00+00:00',
  finishedAt: '2026-10-09T15:00:01+00:00',
  stepType: null,
  handleLabel: null,
  retries: 0,
  nextTryAt: null,
  held: null,
  ...over,
});

const run = { waitUntil: null, triggerId: 'order_created', graph: null };

describe('stepResult', () => {
  it('reads a condition as Yes / No', () => {
    expect(stepResult(row({ stepType: 'condition', output: { result: 'yes' } }), run)).toBe('Yes');
    expect(stepResult(row({ stepType: 'condition', output: { result: 'no' } }), run)).toBe('No');
  });

  it('names the path a Switch took; a condition keeps its Yes / No', () => {
    expect(stepResult(row({ stepType: 'switch', handle: 'case-a', handleLabel: 'VIP' }), run)).toBe('Path: VIP');
    expect(stepResult(row({ stepType: 'switch', handle: 'case-a', handleLabel: null }), run)).not.toMatch(/^Path/);
    expect(
      stepResult(row({ stepType: 'condition', output: { result: 'yes' }, handle: 'then', handleLabel: 'Yes' }), run),
    ).toBe('Yes');
  });

  it('shows the value a Set variable set; its card summary when there is none', () => {
    const set = (type: string, output: Record<string, unknown>) =>
      stepResult(
        row({ stepType: 'set_variable', input: { name: 'Order value', type, value: '{{ order.total }}' }, output }),
        run,
      );
    expect(set('text', { value: 'Hi Ann' })).toBe('Order value = Hi Ann');
    expect(set('text', { value: 'x'.repeat(1000) })).toBe(`Order value = ${'x'.repeat(79)}…`);
    expect(set('number', { value: 3 })).toBe('Order value = 3');
    expect(set('money', { value: 1234.5 })).toBe('Order value = 1234.5');
    expect(set('money', {})).toBe('Order value = Order total');
  });

  it('says until when a waiting wait continues, and when a finished one resumed', () => {
    const wait = { stepType: 'wait' as const, input: { delay: { value: 1, unit: 'days' } } };
    expect(
      stepResult(row({ ...wait, status: 'waiting', finishedAt: null }), {
        ...run,
        waitUntil: '2026-10-10T15:00:00+00:00',
      }),
    ).toMatch(/^until Oct 10(, 2026)? at 3:00/);
    expect(stepResult(row({ ...wait, finishedAt: '2026-10-10T15:00:00+00:00' }), run)).toMatch(
      /^Wait 1 day, resumed Oct 10(, 2026)? at 3:00/,
    );
  });

  it('names who an email went to, the coupon code and the new order status', () => {
    expect(stepResult(row({ stepType: 'send_email', output: { to: 'a@b.com' } }), run)).toBe('Sent to a@b.com');
    expect(stepResult(row({ stepType: 'send_internal_email', output: { to: ['a@b.com', 'c@d.com'] } }), run)).toBe(
      'Sent to a@b.com, c@d.com',
    );
    expect(stepResult(row({ stepType: 'generate_coupon', output: { code: 'YAY-7K2P' } }), run)).toBe('YAY-7K2P');
    expect(stepResult(row({ stepType: 'find_coupon', output: { code: 'SAVE10' } }), run)).toBe('SAVE10');
    expect(
      stepResult(row({ stepType: 'stop_waiting_runs', input: { workflows: [3, 4] }, output: { count: 2 } }), run),
    ).toBe('Stopped 2 waiting runs in 2 workflows');
    expect(
      stepResult(
        row({ stepType: 'stop_waiting_runs', input: { workflows: [3] }, output: { count: 1, 'test-run': 'effect' } }),
        run,
      ),
    ).toBe('Would stop 1 waiting run in 1 workflow');
    expect(
      stepResult(
        row({ stepType: 'change_order_status', input: { status: 'completed' }, output: { to: 'completed' } }),
        run,
      ),
    ).toBe('Set to Completed');
  });

  it('fills another plugin’s result line from the step’s output and config', () => {
    const steps = window.yayMatikMeta.automation.steps;
    const stepType = 'acme_add_points' as Row['stepType'];
    steps[stepType!] = {
      ...steps.add_order_note!,
      plugin: 'acme',
      summary: 'Add {{ config.points }}',
      result: 'New balance: {{ output.balance }} (+{{ config.points }}) in {{ config.tier }} {{ order.total }}',
      fields: [{ key: 'tier', type: 'select', label: 'Tier', options: [{ value: 'gold_2', label: 'Gold' }] }],
    };
    try {
      // A select's value reads as its label.
      expect(stepResult(row({ stepType, input: { points: 10, tier: 'gold_2' }, output: { balance: 35 } }), run)).toBe(
        'New balance: 35 (+10) in Gold {{ order.total }}',
      );
      expect(stepResult(row({ stepType, output: { balance: [1, 2] } }), run)).toBe(
        'New balance: 1, 2 (+) in  {{ order.total }}',
      );
      steps[stepType!] = { ...steps[stepType!]!, result: '' };
      // No result line: the card summary (none here: the step isn't in this test's registry).
      expect(stepResult(row({ stepType, input: { points: 10 } }), run)).toBe('');
    } finally {
      delete steps[stepType!];
    }
  });

  it('prints an enum output’s option label in the result line', () => {
    const steps = window.yayMatikMeta.automation.steps;
    const stepType = 'acme_set_role' as Row['stepType'];
    const options = [{ value: '3', label: 'Gold' }];
    steps[stepType!] = {
      ...steps.add_order_note!,
      plugin: 'acme',
      result: 'Role is now {{ output.role }} ({{ output.note }})',
      outputs: [
        { key: 'role', label: 'New role', type: 'enum', options },
        { key: 'note', label: 'Note', type: 'string', options },
      ],
    };
    try {
      const result = (output: Row['output']) => stepResult(row({ stepType, output }), run);
      expect(result({ role: '3', note: '3' })).toBe('Role is now Gold (3)');
      expect(result({ role: 3 })).toBe('Role is now Gold ()');
      expect(result({ role: 'gone' })).toBe('Role is now gone ()');
    } finally {
      delete steps[stepType!];
    }
  });

  it('says why a step was skipped, failed or cancelled', () => {
    for (const status of ['skipped', 'failed', 'cancelled'] as const) {
      expect(stepResult(row({ stepType: 'send_email', status, error: 'The customer unsubscribed.' }), run)).toBe(
        'The customer unsubscribed.',
      );
    }
  });

  it('falls back to the card summary, and to nothing for a removed step', () => {
    expect(stepResult(row({ stepType: 'add_order_note', input: { note: 'Thanks', type: 'private' } }), run)).not.toBe(
      '',
    );
    expect(stepResult(row({ stepType: null }), run)).toBe('');
  });

  it('names a rule on the loop item with the item’s field, from the run’s graph', () => {
    const graph = {
      nodes: [
        { id: 't', kind: 'trigger', position: { x: 0, y: 0 }, data: { block: 'order_created', config: {} } },
        {
          id: 'fe',
          kind: 'action',
          position: { x: 0, y: 0 },
          data: { block: 'for_each', config: { source: 'order.items' } },
        },
        {
          id: 'c',
          kind: 'condition',
          parentId: 'fe',
          position: { x: 0, y: 0 },
          data: { block: 'condition', config: {} },
        },
      ],
      edges: [
        { id: 't-fe', source: 't', target: 'fe' },
        { id: 'fe-c', source: 'fe', target: 'c', sourceHandle: 'body' },
      ],
    } as WorkflowGraph;
    const condition = row({
      stepId: 'c',
      stepType: 'condition',
      status: 'running',
      finishedAt: null,
      input: {
        match: 'all',
        rules: [{ field: 'loop.item.quantity', operator: 'greater_than', value: '1', valueType: 'value' }],
      },
    });

    expect(stepResult(condition, { ...run, graph })).toBe('Item quantity is greater than 1');
    expect(stepResult(condition, run)).not.toContain('Item quantity');
  });

  it('names the loop’s tags in a body step’s summary, from the run’s graph; the note text isn’t stored', () => {
    const graph = {
      nodes: [
        { id: 't', kind: 'trigger', position: { x: 0, y: 0 }, data: { block: 'order_created', config: {} } },
        {
          id: 'fe',
          kind: 'action',
          position: { x: 0, y: 0 },
          data: { block: 'for_each', config: { source: 'order.items' } },
        },
        {
          id: 'n',
          kind: 'action',
          parentId: 'fe',
          position: { x: 0, y: 0 },
          data: { block: 'add_order_note', config: {} },
        },
      ],
      edges: [
        { id: 't-fe', source: 't', target: 'fe' },
        { id: 'fe-n', source: 'fe', target: 'n', sourceHandle: 'body' },
      ],
    } as WorkflowGraph;
    const note = row({
      stepId: 'n',
      stepType: 'add_order_note',
      input: { type: 'private', note: '{{ loop.index }}: {{ loop.item.name }}' },
    });

    expect(stepResult(note, { ...run, graph })).toBe('Private note: Item number: Item name');
  });

  describe('Get data', () => {
    const get = (stepType: string, output: Record<string, unknown>) =>
      stepResult(row({ stepType: stepType as Row['stepType'], input: { match: 'all', rules: [] }, output }), run);

    it('counts orders with their total as money; no total, no total part', () => {
      expect(get('get_orders', { count: 4, total: 90 })).toBe('Found 4 orders · total $90.00');
      expect(get('get_orders', { count: 1, total: 12.5 })).toBe('Found 1 order · total $12.50');
      expect(get('get_orders', { count: 0, total: 0 })).toBe('Found no orders · total $0.00');
      expect(get('get_orders', { count: 4 })).toBe('Found 4 orders');
      expect(get('get_orders', { count: 0 })).toBe('Found no orders');
    });

    it.each([
      ['get_customers', 'customer'],
      ['get_products', 'product'],
      ['get_coupons', 'coupon'],
    ])('counts %s', (type, noun) => {
      expect(get(type, { count: 0 })).toBe(`Found no ${noun}s`);
      expect(get(type, { count: 1 })).toBe(`Found 1 ${noun}`);
      expect(get(type, { count: 7 })).toBe(`Found 7 ${noun}s`);
      expect(get(type, { count: 7, total: 90 })).toBe(`Found 7 ${noun}s`);
    });

    it('never shows the list output', () => {
      const orders = [{ id: 1, total: 5 }];
      expect(get('get_orders', { count: 1, orders })).toBe('Found 1 order');
      expect(get('get_customers', { count: 1, customers: orders })).not.toMatch(/total|\[object/);
    });
  });
});

describe('retryNote', () => {
  it('says nothing for a step with no retries, or a first try that did not fail into a wait', () => {
    expect(retryNote(row({ retries: 0, attempt: 3 }))).toBeUndefined();
    expect(retryNote(row({ retries: 3, attempt: 1 }))).toBeUndefined();
  });

  it('counts the tries made against the tries allowed, with the next try while the run waits for it', () => {
    expect(retryNote(row({ retries: 3, attempt: 4, status: 'failed', error: 'Couldn’t send the email.' }))).toBe(
      'Tried 4 of 4 times.',
    );
    expect(retryNote(row({ retries: 3, attempt: 2, status: 'completed' }))).toBe('Tried 2 of 4 times.');
    const waiting = row({
      retries: 3,
      attempt: 1,
      status: 'waiting',
      error: 'Couldn’t send the email.',
      nextTryAt: '2026-10-09T15:01:00+00:00',
    });
    expect(retryNote(waiting)).toMatch(/^Tried 1 of 4 times\. Next try at .+\.$/);
    expect(stepResult(waiting, run)).toBe('Couldn’t send the email.');
  });

  it('says why a held step waits, with no try counted, also with the plugin’s kept label', () => {
    for (const label of ['Reward expiry', 'Reward expires on']) {
      const held = row({
        stepType: 'send_email',
        retries: 3,
        status: 'waiting',
        finishedAt: null,
        held: { until: '2027-03-28T07:00:00+00:00', label, date: '2027-03-30' },
      });
      expect(stepResult(held, run)).toMatch(
        new RegExp(
          `^${label} moved to 2027-03-30\\. This step waits until Mar 28, 2027 at .+ so it doesn’t run early, then checks the date again\\.$`,
        ),
      );
      expect(retryNote(held)).toBeUndefined();
    }
  });
});
