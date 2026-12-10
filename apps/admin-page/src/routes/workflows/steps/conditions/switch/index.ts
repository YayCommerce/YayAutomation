import { itemOf } from '../../core/data';
import { defineStep } from '../../core/defineStep';
import { contextRulesIssue, isContextKey, readKeys } from '../criteria/schema';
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
        .filter((key) => !isContextKey(key))
        .map(itemOf),
    ),
  contextIssue: ({ cases }, fields) => cases.map((item) => contextRulesIssue(item, fields)).find(Boolean) ?? null,
  inactivePlugin: inactiveCasePlugin,
  summaryValues: {
    cases: (config) =>
      handles(config)
        .map((handle) => handle.label)
        .join(' · '),
  },
  Form: SwitchForm,
});
