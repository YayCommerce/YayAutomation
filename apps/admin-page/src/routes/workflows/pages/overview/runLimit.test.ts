import { describe, expect, it } from 'vitest';

import { limitText, parseLimit } from './runLimit';

describe('parseLimit', () => {
  it('reads an empty field as no limit', () => {
    expect(parseLimit('')).toEqual({ value: null });
    expect(parseLimit('   ')).toEqual({ value: null });
  });

  it('accepts whole numbers from 1 to 100,000', () => {
    expect(parseLimit('1')).toEqual({ value: 1 });
    expect(parseLimit(' 250 ')).toEqual({ value: 250 });
    expect(parseLimit('100000')).toEqual({ value: 100000 });
  });

  it.each(['0', '100001', '-5', '2.5', '1e3', 'abc', '5 per hour'])('refuses %s with a message', (text) => {
    expect(parseLimit(text)).toHaveProperty('error');
  });
});

describe('limitText', () => {
  it('names the limits that are set', () => {
    expect(limitText({ perHour: 100, perDay: 500 })).toBe('100 per hour, 500 per day');
    expect(limitText({ perHour: 100, perDay: null })).toBe('100 per hour');
    expect(limitText({ perHour: null, perDay: 500 })).toBe('500 per day');
  });

  it('is null without a limit', () => {
    expect(limitText({ perHour: null, perDay: null })).toBeNull();
  });
});
