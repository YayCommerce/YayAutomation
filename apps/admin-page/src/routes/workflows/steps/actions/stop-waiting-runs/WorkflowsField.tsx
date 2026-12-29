import { X } from 'lucide-react';
import { __, sprintf } from '@wordpress/i18n';

import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { useWorkflowsQuery } from '../../../api/workflow.query';
import { ConfigField } from '../../core/fields/ConfigField';
import type { DrawnField } from '../../core/fields/StepForm';
import { workflowIds, WORKFLOWS_MAX } from './schema';

/** The workflows whose waiting runs it ends, ticked from the store's list, read again each time the panel opens. */
export function WorkflowsField({ id, field, value, onChange, errors }: DrawnField & { id: string }) {
  // React Query's defaults fetch the list again on each mount, so a workflow made since shows.
  const { data: workflows, isPending, error, refetch } = useWorkflowsQuery();
  const chosen = workflowIds(value);
  const toggle = (workflowId: number, on: boolean) =>
    onChange(on ? [...chosen, workflowId] : chosen.filter((each) => each !== workflowId));
  // The label goes to the first box: a list can't be labelled.
  const first = workflows?.[0] ? `${id}-${workflows[0].id}` : id;
  const full = chosen.length >= WORKFLOWS_MAX;
  const deleted = workflows ? chosen.filter((each) => !workflows.some((workflow) => Number(workflow.id) === each)) : [];

  return (
    <ConfigField
      label={field.label}
      htmlFor={first}
      errors={errors}
      description={
        full
          ? sprintf(
              /* translators: %d: most workflows one step can name, 50 */
              __('You can choose up to %d workflows.', 'yaymatik-automation-for-woocommerce'),
              WORKFLOWS_MAX,
            )
          : undefined
      }
    >
      {isPending ? (
        <p className="text-muted-foreground text-[13px]">
          {__('Loading workflows…', 'yaymatik-automation-for-woocommerce')}
        </p>
      ) : error ? (
        <div className="flex items-center gap-2">
          <p className="text-destructive text-[13px]">
            {__('The workflows could not be loaded.', 'yaymatik-automation-for-woocommerce')}
          </p>
          <Button variant="outline" size="sm" onClick={() => refetch()}>
            {__('Retry', 'yaymatik-automation-for-woocommerce')}
          </Button>
        </div>
      ) : (
        <ul id={id} role="group" aria-label={field.label} className="flex max-h-60 flex-col gap-2 overflow-y-auto">
          {workflows.map((workflow) => {
            const workflowId = Number(workflow.id);
            const box = `${id}-${workflow.id}`;
            return (
              <li key={workflow.id} className="flex items-center gap-2">
                <Checkbox
                  id={box}
                  checked={chosen.includes(workflowId)}
                  disabled={full && !chosen.includes(workflowId)}
                  onCheckedChange={(on) => toggle(workflowId, on === true)}
                />
                <label htmlFor={box} className="text-sm">
                  {workflow.name}
                </label>
              </li>
            );
          })}
          {deleted.map((workflowId) => {
            const name = sprintf(
              /* translators: %d: workflow id */ __('Workflow #%d (deleted)', 'yaymatik-automation-for-woocommerce'),
              workflowId,
            );
            return (
              <li key={workflowId} className="text-muted-foreground flex items-center gap-2 text-sm">
                {name}
                <Button
                  variant="ghost"
                  size="icon-sm"
                  aria-label={sprintf(
                    /* translators: %s: "Workflow #4 (deleted)" */ __(
                      'Remove %s',
                      'yaymatik-automation-for-woocommerce',
                    ),
                    name,
                  )}
                  onClick={() => toggle(workflowId, false)}
                >
                  <X aria-hidden />
                </Button>
              </li>
            );
          })}
        </ul>
      )}
    </ConfigField>
  );
}
