import { describe, expect, it } from 'vitest';

import { stopStep } from '.';
import { plainSummary } from '../../core/marks';

const summary = (reason: string) => plainSummary(stopStep.summary({ reason }, null) as string);

describe('stop', () => {
  it('shows the default reason when none is set, as the run would end with', () => {
    expect(summary('')).toBe('The workflow stopped the run.');
    expect(summary('  ')).toBe('The workflow stopped the run.');
    expect(summary('Low total')).toBe('Low total');
  });
});
