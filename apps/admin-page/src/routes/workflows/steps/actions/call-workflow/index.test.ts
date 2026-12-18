import { describe, expect, it } from 'vitest';

import { callWorkflowStep } from '.';

describe('call workflow', () => {
  it('needs a numeric workflow id, as PHP validate() does', () => {
    expect(callWorkflowStep.firstError({ workflow: '', inputs: {} })).toBe('Call workflow needs a workflow.');
    expect(callWorkflowStep.firstError({ workflow: 'abc', inputs: {} })).toBe('Choose a workflow.');
    expect(callWorkflowStep.firstError({ workflow: '7', inputs: {} })).toBeNull();
  });

  it('keeps well-formed keys with one-line values, as PHP sanitize() does', () => {
    expect(
      callWorkflowStep.normalize({ workflow: 7, inputs: { qty: ' a\n b ', 'Bad Key': 'x', list: ['no'] } }),
    ).toEqual({ workflow: '7', inputs: { qty: 'a b' } });
    expect(callWorkflowStep.normalize({ workflow: '', inputs: [] })).toEqual({ workflow: '', inputs: {} });
  });

  it('reads the merge tags of every mapped value', () => {
    expect(
      callWorkflowStep.tags({ workflow: '7', inputs: { a: '{{ order.total }}', b: 'x {{ customer.email }}' } }),
    ).toEqual([
      { field: 'inputs', path: 'order.total' },
      { field: 'inputs', path: 'customer.email' },
    ]);
  });
});
