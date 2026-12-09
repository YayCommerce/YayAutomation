import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import type { StepId } from '@yaymatik/types';
import { describe, expect, it } from 'vitest';

import { steps } from '..';

/** Shared with PHP `HandlesFixtureTest`. */
const { cases } = JSON.parse(
  readFileSync(resolve(__dirname, '../../../../../../../tests/fixtures/handles.json'), 'utf8'),
) as {
  cases: { name: string; step: StepId; config: Record<string, unknown>; handles: { id: string; label: string }[] }[];
};

describe('handles', () => {
  // A Pro step's cases run only where Pro is.
  it.each(cases.filter((c) => steps[c.step]).map((c) => [c.name, c] as const))(
    '%s',
    (_name, { step, config, handles }) => {
      expect(steps[step].handles(config)).toEqual(handles);
    },
  );
});
