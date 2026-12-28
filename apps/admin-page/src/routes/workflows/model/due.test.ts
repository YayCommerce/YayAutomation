import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import type { DueSetting, DueWhen } from '@yaymatik/types';
import { describe, expect, it } from 'vitest';

import { dueChoiceLabel, dueSummary, dueTiming } from './due';

/** The cases PHP `DueSchemaTest` runs through `GraphSchema::prepare()` and `DueTiming::of()`. */
const fixture = JSON.parse(
  readFileSync(resolve(__dirname, '../../../../../../tests/fixtures/due-timings.json'), 'utf8'),
) as { offered: DueWhen[]; cases: { name: string; due: DueSetting | null; timing: DueSetting | null }[] };

const meta = { label: 'Reward expiry', when: ['before', 'on', 'after'] as DueWhen[] };

describe('due-date timing', () => {
  it('accepts the timings PHP accepts', () => {
    for (const { name, due, timing } of fixture.cases) {
      expect(dueTiming(due ?? undefined, fixture.offered), name).toEqual(timing);
    }
  });

  it('summarizes the card in singular and plural days', () => {
    expect(dueSummary({ when: 'before', days: 3 }, meta)).toBe('3 days before Reward expiry');
    expect(dueSummary({ when: 'before', days: 1 }, meta)).toBe('1 day before Reward expiry');
    expect(dueSummary({ when: 'after', days: 1 }, meta)).toBe('1 day after Reward expiry');
    expect(dueSummary({ when: 'after', days: 14 }, meta)).toBe('14 days after Reward expiry');
    expect(dueSummary({ when: 'on' }, meta)).toBe('On the day of Reward expiry');
    expect(dueSummary({ when: 'before' }, meta)).toBeNull();
    expect(dueSummary(undefined, meta)).toBeNull();
  });

  it('adds every year to a yearly date', () => {
    const yearly = { label: 'Birthday', type: 'yearly', when: ['before', 'on', 'after'] as DueWhen[] };
    expect(dueSummary({ when: 'before', days: 3 }, yearly)).toBe('3 days before Birthday, every year');
    expect(dueSummary({ when: 'before', days: 1 }, yearly)).toBe('1 day before Birthday, every year');
    expect(dueSummary({ when: 'after', days: 1 }, yearly)).toBe('1 day after Birthday, every year');
    expect(dueSummary({ when: 'after', days: 14 }, yearly)).toBe('14 days after Birthday, every year');
    expect(dueSummary({ when: 'on' }, yearly)).toBe('On the day of Birthday, every year');
    expect(dueSummary({ when: 'on' }, { ...yearly, type: 'date' })).toBe('On the day of Birthday');
  });

  it('labels the choices by the number typed', () => {
    expect(dueChoiceLabel('before', 1)).toBe('day before');
    expect(dueChoiceLabel('before', 3)).toBe('days before');
    expect(dueChoiceLabel('on', 3)).toBe('On the day');
    expect(dueChoiceLabel('after', 0)).toBe('days after');
  });
});
