import type { RunStepRow } from '@yaymatik/types';
import { describe, expect, it } from 'vitest';

import { steps } from '@/routes/workflows/steps';

const step = steps.send_to_zapier_make!;

describe('send to Zapier or Make', () => {
  it('keeps only the Destination URL and checks it as PHP validate() does', () => {
    expect(step.normalize({ url: 'https://hooks.zapier.com/hooks/catch/1/a/', method: 'GET' })).toEqual({
      url: 'https://hooks.zapier.com/hooks/catch/1/a/',
    });
    expect(step.firstIssue({ url: 'https://hook.eu1.make.com/abc' })).toBeNull();
    expect(step.firstIssue({ url: '' })?.field).toBe('url');
    expect(step.firstIssue({ url: 'hooks.zapier.com/x' })?.field).toBe('url');
    expect(step.firstIssue({ url: 'https://hooks.zapier.com/x/{{ order.number }}' })?.field).toBe('url');
  });

  it('gives later steps nothing and names its run by the line PHP wrote', () => {
    expect(step.outputs({ url: 'https://hooks.zapier.com/x' })).toEqual([]);
    const row = {
      output: { 'run-detail': { line: 'POST hooks.zapier.com/•••• a1b2 → 200 in 3 ms', request: 'POST x' } },
    } as unknown as RunStepRow;
    expect(step.result?.(row, {} as never, 'summary')).toBe('POST hooks.zapier.com/•••• a1b2 → 200 in 3 ms');
  });
});
