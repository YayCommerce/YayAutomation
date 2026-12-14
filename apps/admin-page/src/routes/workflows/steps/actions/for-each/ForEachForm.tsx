import { useMemo } from 'react';
import { __, sprintf } from '@wordpress/i18n';

import { schemaFromFields } from '../../core/fields/catalogSchema';
import { StepForm } from '../../core/fields/StepForm';
import { useVariableScope } from '../../core/fields/variableScope';
import type { StepFormProps } from '../../core/types';

/** The list is one of the fixed ones, or a Get data step's above this one. */
export function ForEachForm({ config, onChange }: StepFormProps<Record<string, unknown>>) {
  const { lists, steps } = useVariableScope();
  const catalog = window.yayMatikMeta.automation.steps.for_each!;
  const fields = useMemo(
    () =>
      catalog.fields.map((field) =>
        field.key === 'source'
          ? {
              ...field,
              options: [
                ...(field.options ?? []),
                ...lists.map((list) => ({
                  value: list.path,
                  label: sprintf(
                    /* translators: 1: a Get data step's name, 2: what it finds, e.g. "Orders" */
                    __('%1$s: %2$s', 'yaymatik-automation-for-woocommerce'),
                    steps[list.stepId]?.label ?? list.stepId,
                    list.label,
                  ),
                })),
              ],
            }
          : field,
      ),
    [catalog.fields, lists, steps],
  );
  return (
    <StepForm fields={fields} schema={schemaFromFields(fields, catalog.label)} config={config} onChange={onChange} />
  );
}
