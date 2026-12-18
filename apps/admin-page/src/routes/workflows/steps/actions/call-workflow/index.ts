import { defineStep } from '../../core/defineStep';
import { CallWorkflowForm } from './Form';
import { defaults, normalize, schema, type CallWorkflowConfig } from './schema';

export const callWorkflowStep = defineStep<CallWorkflowConfig>({
  id: 'call_workflow',
  kind: 'action',
  schema,
  defaults,
  normalize,
  Form: CallWorkflowForm,
});
