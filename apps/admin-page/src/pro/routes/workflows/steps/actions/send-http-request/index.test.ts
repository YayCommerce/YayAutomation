import type { RunStepRow } from '@yaymatik/types';
import { describe, expect, it } from 'vitest';

import { steps } from '@/routes/workflows/steps';
import { plainSummary } from '@/routes/workflows/steps/core/marks';

const step = steps.send_http_request!;
const issue = (config: Record<string, unknown>) =>
  step.firstIssue({ url: 'https://crm.example.test/api/leads', ...config });

describe('send HTTP request', () => {
  it('cleans headers and keeps only top-level learned fields, as PHP sanitize() does', () => {
    const config = step.normalize({
      headers: [{ name: ' X-Source ', value: 'yaymatik' }, { name: '', value: '' }, 'junk'],
      fields: [
        { key: 'id', type: 'text', sample: 'crm_1' },
        { key: 'owner.email', type: 'email', sample: 'a@b.c' },
      ],
      stray: 1,
    });
    expect(config.headers).toEqual([{ name: 'X-Source', value: 'yaymatik' }]);
    expect(config.fields).toEqual([{ key: 'id', type: 'text', sample: 'crm_1' }]);
    expect(config).not.toHaveProperty('stray');
    expect(config.method).toBe('POST');
    expect(config.body).toBe('all');
  });

  it('checks the typed server, custom JSON and header names as PHP validate() does', () => {
    expect(issue({})).toBeNull();
    expect(issue({ url: 'https://crm.example.test/leads/{{ order.number }}' })).toBeNull();
    expect(issue({ url: '{{ trigger.url }}/leads' })?.field).toBe('url');
    expect(issue({ url: 'https://{{ trigger.host }}/x' })?.field).toBe('url');
    expect(issue({ body: 'custom', json: '{ "total": {{ order.total }} }' })).toBeNull();
    expect(issue({ body: 'custom', json: '{ "total": }' })?.field).toBe('json');
    expect(issue({ method: 'GET', body: 'custom', json: '{' })).toBeNull();
    expect(issue({ headers: [{ name: 'Bad name', value: 'x' }] })?.field).toBe('headers');
  });

  it('gives later steps the status and each learned field', () => {
    expect(
      step
        .outputs({ fields: [{ key: 'score', type: 'number', sample: '3' }] })
        .map((output) => [output.key, output.type]),
    ).toEqual([
      ['status', 'number'],
      ['body_score', 'number'],
    ]);
  });

  it('names the address by host and path on its card, and its run by the line PHP wrote', () => {
    expect(plainSummary(step.summary({ method: 'PUT', url: 'https://crm.example.test/api/leads/?x=1' }))).toBe(
      'PUT crm.example.test/api/leads',
    );
    const row = {
      output: { 'run-detail': { line: 'POST x → 200 in 3 ms', request: 'POST x' } },
    } as unknown as RunStepRow;
    expect(step.result?.(row, {} as never, 'summary')).toBe('POST x → 200 in 3 ms');
  });
});
