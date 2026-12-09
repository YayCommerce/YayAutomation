import { describe, expect, it } from 'vitest';

import { abSplitStep } from '.';

const step = abSplitStep();
const variant = (id: string, weight: unknown, label = '') => ({ id, label, weight });

describe('A/B split', () => {
  it('starts as A and B at 50 each', () => {
    expect(step.handles(step.defaults())).toEqual([
      { id: 'a', label: 'A' },
      { id: 'b', label: 'B' },
    ]);
    expect(step.firstError(step.defaults())).toBeNull();
  });

  it('checks the shares as PHP validate() does', () => {
    const error = (variants: unknown[]) => step.firstError({ variants });
    expect(error([variant('a', 30), variant('b', 70)])).toBeNull();
    expect(error([variant('a', 100)])).toBe('Use 2 to 5 paths.');
    expect(error([variant('a', 40), variant('b', 40)])).toBe('The shares must add up to 100%.');
    expect(error([variant('a', 50.5), variant('b', 49.5)])).toBe('Each share is a whole number from 1 to 99.');
    expect(error([variant('a', 0), variant('b', 100)])).toBe('Each share is a whole number from 1 to 99.');
    expect(error([variant('a', 50), variant('a', 50)])).toBe('Each path needs its own id.');
    expect(error([variant('a', '50'), variant('b', '50')])).toBeNull();
  });
});
