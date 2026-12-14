import * as v from 'valibot';

import { messages } from '../../../model/messages';
import {
  criteriaErrors,
  isGroup,
  itemSchema,
  normalize as normalizeCriteria,
  type CriteriaConfig,
  type CriteriaItem,
} from '../../conditions/criteria/schema';
import { fieldByKey } from '../../core/data';

/** Mirrors includes/Workflow/Actions/GetData.php: the rules of a Condition (none needed), and the order of the list. */
export type GetDataConfig = CriteriaConfig & { sort: 'asc' | 'desc' };

export const defaults = (): GetDataConfig => ({ match: 'all', rules: [], sort: 'desc' });

/** The rules that name data, and the groups that still hold one: a blank row is a form's, not a filter. Mirrors PHP `GetData::filled()`. */
const filled = (items: CriteriaItem[]): CriteriaItem[] =>
  items.flatMap((item): CriteriaItem[] => {
    if (!isGroup(item)) return item.field ? [item] : [];
    const rules = item.rules.filter((rule) => rule.field);
    return rules.length ? [{ ...item, rules }] : [];
  });

export const normalize = (config: Record<string, unknown>): GetDataConfig => {
  const { match, rules } = normalizeCriteria(config);
  return { match, rules: filled(rules), sort: config.sort === 'asc' ? 'asc' : 'desc' };
};

/** The first error of the filters: each rule's own, and a field the store can't read in a query. */
function filterError(items: CriteriaItem[]) {
  const unreadable = items
    .flatMap((item) => (isGroup(item) ? item.rules : [item]))
    .some((rule) => !fieldByKey(rule.field)?.queryable);
  if (unreadable) return messages.queryField;
  for (const error of criteriaErrors(items)) {
    if (typeof error === 'string') return error;
    const inner = error && (error.own ?? error.rules.find(Boolean));
    if (inner) return inner;
  }
  return null;
}

export const schema = v.pipe(
  v.object({
    match: v.picklist(['all', 'any']),
    rules: v.array(itemSchema),
    sort: v.picklist(['asc', 'desc']),
  }),
  v.rawCheck(({ dataset, addIssue }) => {
    if (!dataset.typed || !dataset.value.rules.length) return;
    const error = filterError(dataset.value.rules);
    if (error) addIssue({ message: error });
  }),
);
