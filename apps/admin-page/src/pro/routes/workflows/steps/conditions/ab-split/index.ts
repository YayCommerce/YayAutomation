import { defineStep } from '@/routes/workflows/steps/core/defineStep';
import type { Step } from '@/routes/workflows/steps/core/types';
import { AbSplitForm } from './Form';
import { handles, normalize, schema, type AbSplitConfig } from './schema';

export const abSplitStep = (): Step =>
  defineStep<AbSplitConfig>({
    id: 'ab_split',
    kind: 'condition',
    schema,
    normalize,
    handles,
    summaryValues: {
      variants: (config) =>
        handles(config)
          .map((handle, index) => `${handle.label} ${config.variants[index].weight}%`)
          .join(' · '),
    },
    Form: AbSplitForm,
  });
