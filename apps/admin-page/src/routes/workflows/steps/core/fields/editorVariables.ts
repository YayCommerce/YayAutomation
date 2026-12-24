import { __, sprintf } from '@wordpress/i18n';

import { itemLabel } from '../data';
import { groupVariables, type Variable } from '../variables';
import type { VariableScope } from './variableScope';

/**
 * The group each variable shows under in a plugin's editor, by key: a data item by its label (a relation as
 * "Order › Customer"), trigger facts by the trigger's label, a step's outputs by the step's label, numbered in graph
 * order when two steps share one ("Condition 1", "Condition 2").
 */
export function editorVariableGroups(
  variables: Variable[],
  { trigger, steps }: Pick<VariableScope, 'trigger' | 'steps'>,
): Map<string, string> {
  const groups = groupVariables(variables);
  const stepLabel = (id: string) => steps[id]?.label ?? id;
  const stepIds = groups.filter((group) => group.source === 'step').map((group) => group.id);
  const numberedLabel = new Map<string, string>();
  for (const id of stepIds) {
    const same = stepIds.filter((other) => stepLabel(other) === stepLabel(id));
    numberedLabel.set(id, same.length > 1 ? `${stepLabel(id)} ${same.indexOf(id) + 1}` : stepLabel(id));
  }

  const labels = new Map<string, string>();
  for (const group of groups) {
    for (const section of group.sections) {
      let label: string;
      if (group.source === 'step') label = numberedLabel.get(group.id) ?? group.id;
      else if (group.source === 'loop') label = __('Loop item', 'yaymatik-automation-for-woocommerce');
      else if (group.id === 'trigger') label = trigger?.label ?? itemLabel('trigger');
      else
        label = section.label
          ? /* translators: 1: a data item, e.g. Order; 2: a related item, e.g. Customer */
            sprintf(__('%1$s › %2$s', 'yaymatik-automation-for-woocommerce'), itemLabel(group.id), section.label)
          : itemLabel(group.id);

      for (const variable of section.variables) {
        labels.set(variable.key, label);
      }
    }
  }
  return labels;
}
