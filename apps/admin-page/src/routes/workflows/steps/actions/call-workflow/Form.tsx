import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';

import { Button } from '@/components/ui/button';
import { Field, FieldDescription, FieldError, FieldLabel } from '@/components/ui/field';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useWorkflowsQuery } from '../../../api/workflow.query';
import { useShowErrors } from '../../core/fields/feedback';
import { TextField } from '../../core/fields/widgets';
import type { StepFormProps } from '../../core/types';
import { inputTypeLabels, normalize as normalizeInputs } from '../../triggers/called-by/schema';
import { normalize, type CallWorkflowConfig } from './schema';

/** A workflow's declared inputs, or null when it doesn't start with Called by workflow. */
const declaredInputs = (graph: { nodes: { kind: string; data: { block: string | null; config: unknown } }[] }) => {
  const trigger = graph.nodes.find((node) => node.kind === 'trigger');
  return trigger?.data.block === 'called_by'
    ? normalizeInputs((trigger.data.config ?? {}) as Record<string, unknown>).inputs
    : null;
};

/** Pick a workflow that starts with "Called by workflow", then fill each of its inputs, with variables. */
export function CallWorkflowForm({ config, onChange }: StepFormProps<CallWorkflowConfig>) {
  const [value, setValue] = useState(() => normalize(config));
  // Fetched here, so it also loads when the editor was opened directly and the list was never visited.
  const { data: workflows, isPending, error, refetch } = useWorkflowsQuery();
  const showErrors = useShowErrors();

  const callable = (workflows ?? []).filter((workflow) => declaredInputs(workflow.graph) !== null);
  const target = workflows?.find((workflow) => workflow.id === value.workflow);
  const declared = target ? declaredInputs(target.graph) : null;
  const stale = declared ? Object.keys(value.inputs).filter((key) => !declared.some((input) => input.key === key)) : [];

  const update = (next: CallWorkflowConfig) => {
    setValue(next);
    onChange(next);
  };
  // Choosing another workflow starts its inputs empty; a key the target no longer declares goes at the next change.
  const choose = (workflow: string) => update({ workflow, inputs: {} });
  const setInput = (key: string, text: string) => {
    const kept = Object.fromEntries(Object.entries(value.inputs).filter(([each]) => !stale.includes(each)));
    update({ ...value, inputs: { ...kept, [key]: text } });
  };

  const missing = value.workflow !== '' && !!workflows && !target;
  const problem =
    showErrors && value.workflow === ''
      ? __('Call workflow needs a workflow.', 'yaymatik-automation-for-woocommerce')
      : null;

  return (
    <div className="flex flex-col gap-3">
      <Field data-invalid={!!problem}>
        <FieldLabel htmlFor="step-call-workflow">{__('Workflow', 'yaymatik-automation-for-woocommerce')}</FieldLabel>
        {isPending ? (
          <p className="text-muted-foreground text-[13px]">
            {__('Loading workflows…', 'yaymatik-automation-for-woocommerce')}
          </p>
        ) : error ? (
          <div className="flex items-center gap-2">
            <FieldError>{__('The workflows could not be loaded.', 'yaymatik-automation-for-woocommerce')}</FieldError>
            <Button variant="outline" size="sm" onClick={() => refetch()}>
              {__('Retry', 'yaymatik-automation-for-woocommerce')}
            </Button>
          </div>
        ) : (
          <Select value={value.workflow} onValueChange={choose}>
            <SelectTrigger id="step-call-workflow" aria-invalid={!!problem}>
              <SelectValue placeholder={__('Choose a workflow', 'yaymatik-automation-for-woocommerce')} />
            </SelectTrigger>
            <SelectContent>
              {callable.map((workflow) => (
                <SelectItem key={workflow.id} value={workflow.id}>
                  {workflow.status === 'active'
                    ? workflow.name
                    : /* translators: %s: a workflow's name */ sprintf(
                        __('%s (off)', 'yaymatik-automation-for-woocommerce'),
                        workflow.name,
                      )}
                </SelectItem>
              ))}
              {missing && (
                <SelectItem value={value.workflow}>
                  {__('Workflow deleted', 'yaymatik-automation-for-woocommerce')}
                </SelectItem>
              )}
              {target && declared === null && (
                <SelectItem value={target.id}>
                  {
                    /* translators: %s: a workflow's name */ sprintf(
                      __('%s (no longer starts with Called by workflow)', 'yaymatik-automation-for-woocommerce'),
                      target.name,
                    )
                  }
                </SelectItem>
              )}
            </SelectContent>
          </Select>
        )}
        {problem && <FieldError>{problem}</FieldError>}
        <FieldDescription>
          {__(
            'Only workflows that start with “Called by workflow” are listed. This step starts it and goes on without waiting.',
            'yaymatik-automation-for-woocommerce',
          )}
        </FieldDescription>
      </Field>

      {(declared ?? []).map((input) => (
        <TextField
          key={input.key}
          id={`step-call-input-${input.key}`}
          label={input.required && input.default === '' ? `${input.label} *` : input.label}
          help={sprintf(
            /* translators: %s: an input's type, e.g. "Number" */
            __('%s. Leave empty to use the default.', 'yaymatik-automation-for-woocommerce'),
            inputTypeLabels[input.type],
          )}
          variables
          value={value.inputs[input.key] ?? ''}
          onChange={(text) => setInput(input.key, text)}
          onBlur={() => undefined}
          invalid={false}
          errors={[]}
        />
      ))}

      {stale.length > 0 && (
        <p className="text-muted-foreground text-[12.5px]">
          {sprintf(
            /* translators: %s: input keys the called workflow no longer has */
            __(
              'No longer an input of that workflow, dropped on the next change: %s',
              'yaymatik-automation-for-woocommerce',
            ),
            stale.join(', '),
          )}
        </p>
      )}
    </div>
  );
}
