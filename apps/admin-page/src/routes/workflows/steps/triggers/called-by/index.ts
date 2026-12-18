import { defineStep } from '../../core/defineStep';
import { CalledByForm } from './Form';
import { defaults, facts, normalize, schema, type CalledByConfig } from './schema';

/** Its inputs are the trigger's facts: `trigger.<key>` in the steps below. */
export const calledByStep = defineStep<CalledByConfig>({
  id: 'called_by',
  kind: 'trigger',
  schema,
  defaults,
  normalize,
  facts,
  Form: CalledByForm,
});
