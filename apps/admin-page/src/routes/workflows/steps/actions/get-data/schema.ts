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
import { entities, type DataField, type FieldSource } from '../../core/data';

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

/** The fields of an entity a query can read: the only ones its filters offer. */
export function queryableFields(item: string): DataField[] {
  return entities.find((entity) => entity.id === item)?.fields.filter((field) => field.queryable) ?? [];
}

/** What a Get data step's filters may name: its own entity's queryable fields, never the trigger's or a step's. */
export function entityFields(item: string): FieldSource {
  const own = queryableFields(item);
  return {
    trigger: null,
    field: (key) => own.find((field) => field.key === key),
    label: (path) => own.find((field) => field.key === path)?.label,
    lists: [],
  };
}

/** The first error of the filters: each rule's own, and a field the store can't read in a query. */
function filterError(items: CriteriaItem[], fields: FieldSource) {
  const unreadable = items
    .flatMap((item) => (isGroup(item) ? item.rules : [item]))
    .some((rule) => !fields.field(rule.field));
  if (unreadable) return messages.queryField;
  for (const error of criteriaErrors(items, fields)) {
    if (typeof error === 'string') return error;
    const inner = error && (error.own ?? error.rules.find(Boolean));
    if (inner) return inner;
  }
  return null;
}

/** The settings schema of the step that finds `item`. */
export const schemaFor = (item: string) => {
  const fields = entityFields(item);
  return v.pipe(
    v.object({
      match: v.picklist(['all', 'any']),
      rules: v.array(itemSchema),
      sort: v.picklist(['asc', 'desc']),
    }),
    v.rawCheck(({ dataset, addIssue }) => {
      if (!dataset.typed || !dataset.value.rules.length) return;
      const error = filterError(dataset.value.rules, fields);
      if (error) addIssue({ message: error });
    }),
  );
};
