import { itemOf } from '../../core/data';
import { defineStep } from '../../core/defineStep';
import { factIssue, readKeys } from '../criteria/schema';
import { SwitchForm } from './Form';
import { defaults, handles, inactiveCasePlugin, normalize, schema, type SwitchConfig } from './schema';

/** Rules come from the Condition step, one set per case. */
export const switchStep = defineStep<SwitchConfig>({
  id: 'switch',
  kind: 'condition',
  schema,
  defaults,
  normalize,
  handles,
  uses: ({ cases }) =>
    cases.flatMap((item) =>
      readKeys(item.rules)
        .filter((key) => !key.startsWith('trigger.'))
        .map(itemOf),
    ),
  contextIssue: ({ cases }, trigger) => cases.map((item) => factIssue(item, trigger)).find(Boolean) ?? null,
  inactivePlugin: inactiveCasePlugin,
  summaryValues: {
    cases: (config) =>
      handles(config)
        .map((handle) => handle.label)
        .join(' · '),
  },
  Form: SwitchForm,
});
