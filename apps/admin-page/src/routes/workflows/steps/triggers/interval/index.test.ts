import type { WorkflowGraph } from '@yaymatik/types';
import { describe, expect, it } from 'vitest';

import { intervalStep as step } from '.';
import { steps } from '../..';
import { availableData } from '../../../model/validation';
import { plainSummary } from '../../core/marks';

const config = (over: Record<string, unknown> = {}) => ({ ...step.defaults(), ...over });

describe('Interval config', () => {
  it('starts as a daily run at 09:00 and stores the keys PHP does', () => {
    expect(step.defaults()).toEqual({
      unit: 'days',
      every_minutes: '15',
      every_hours: '1',
      every_days: '1',
      time: '09:00',
      weekdays: [],
    });
    expect(step.kind).toBe('trigger');
    expect(step.provides).toEqual([]);
  });

  it('reads the schedule on the card', () => {
    const text = (over: Record<string, unknown>) => plainSummary(step.summary(config(over)));
    expect(text({})).toMatch(/^Every day at 9:00\s?(AM|am) · Any day$/);
    expect(text({ unit: 'minutes', every_minutes: '20' })).toBe('Every 20 minutes · Any day');
    expect(text({ unit: 'hours', every_hours: '1', weekdays: ['1', '2', '3', '4', '5'] })).toBe(
      'Every 1 hour · Mon–Fri',
    );
    expect(text({ unit: 'hours', every_hours: '6', weekdays: ['6', '7'] })).toBe('Every 6 hours · Sat, Sun');
    expect(text({ every_days: '3', time: '18:30' })).toMatch(/^Every 3 days at 6:30\s?(PM|pm) · Any day$/);
  });

  it('reads a count outside the unit’s list as the default, as PHP does', () => {
    expect(step.normalize(config({ unit: 'minutes', every_minutes: '5' })).every_minutes).toBe('15');
    expect(step.normalize(config({ unit: 'weeks' })).unit).toBe('days');
    expect(step.normalize({}).time).toBe('');
  });

  it('gives the messages PHP validate() gives', () => {
    expect(step.firstError(config())).toBeNull();
    expect(step.firstError(config({ time: '' }))).toBe('Enter a time, e.g. 09:00.');
    expect(step.firstIssue(config({ time: '9:15' }))?.field).toBe('time');
    expect(step.firstError(config({ unit: 'hours', time: '' }))).toBeNull();
    expect(step.firstError(config({ every_days: '2', weekdays: ['1'] }))).toBe(
      'Choose days of the week only when it repeats every 1 day.',
    );
    expect(step.firstIssue(config({ every_days: '2', weekdays: ['1'] }))?.field).toBe('weekdays');
    expect(step.firstError(config({ unit: 'hours', every_hours: '6', weekdays: ['6'] }))).toBeNull();
  });
});

describe('a workflow on Interval', () => {
  const graph = (block: string, workflowConfig: Record<string, unknown>): WorkflowGraph => ({
    nodes: [
      { id: 't', kind: 'trigger', position: { x: 0, y: 0 }, data: { block: 'interval', config: config() } },
      { id: 'a', kind: 'action', position: { x: 0, y: 100 }, data: { block, config: workflowConfig } },
    ],
    edges: [{ id: 't-a', source: 't', target: 'a' }],
  });

  it('offers no order or customer data to any step', () => {
    const at = availableData(graph('send_internal_email', {}))!('a');
    expect(at).toContain('site');
    expect(at).not.toContain('order');
    expect(at).not.toContain('customer');
  });

  it('refuses a step that needs an order, and a tag that reads one', () => {
    const at = availableData(graph('add_order_note', {}))!('a');
    expect(steps.add_order_note.requires.every((item) => at.includes(item))).toBe(false);
    expect(steps.send_internal_email.requires.every((item) => at.includes(item))).toBe(true);
  });
});
