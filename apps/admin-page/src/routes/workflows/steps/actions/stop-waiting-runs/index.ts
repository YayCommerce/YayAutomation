import { defineStep } from '../../core/defineStep';
import { normalize, schema } from './schema';
import { WorkflowsField } from './WorkflowsField';

/** Form comes from includes/Workflow/Actions/StopWaitingRuns.php `fields()`; the workflows are listed here. */
export const stopWaitingRunsStep = defineStep({
  id: 'stop_waiting_runs',
  kind: 'action',
  schema,
  normalize,
  defaults: () => ({ workflows: [] }),
  own: { workflows: WorkflowsField },
});
