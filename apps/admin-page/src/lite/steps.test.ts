import { expect, it } from 'vitest';

import { steps } from '@/routes/workflows/steps';

const count = (kind: string) => Object.values(steps).filter((step) => step.kind === kind).length;

it('picks from the 13 triggers and 14 actions of the free edition', () => {
  expect([count('trigger'), count('action')]).toEqual([13, 14]);
});
