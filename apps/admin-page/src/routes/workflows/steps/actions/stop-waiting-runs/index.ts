import { defineStep } from '../../core/defineStep';
import { PLACEHOLDER, value } from '../../core/marks';
import { normalize, schema, workflowIds, workflowsText } from './schema';
import { WorkflowsField } from './WorkflowsField';

/** Form comes from includes/Workflow/Actions/StopWaitingRuns.php `fields()`; the workflows are listed here. */
export const stopWaitingRunsStep = defineStep({
  id: 'stop_waiting_runs',
  kind: 'action',
  schema,
  normalize,
  defaults: () => ({ workflows: [] }),
  summaryValues: {
    workflows: ({ workflows }) => {
      const count = workflowIds(workflows).length;
      return count ? value(workflowsText(count)) : PLACEHOLDER;
    },
  },
  own: { workflows: WorkflowsField },
});
