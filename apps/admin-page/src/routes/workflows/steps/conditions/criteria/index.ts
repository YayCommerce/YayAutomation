import { __, _n, sprintf } from '@wordpress/i18n';

import {
  fieldByKey,
  isRelative,
  itemOf,
  needsValue,
  operatorLabels,
  type DataField,
  type FieldSource,
} from '../../core/data';
import { defineStep, PLACEHOLDER, value } from '../../core/defineStep';
import { missing } from '../../core/marks';
import { CriteriaForm } from './Form';
import {
  contextRulesIssue,
  defaults,
  inactiveRulePlugin,
  isContextKey,
  isGroup,
  joinerText,
  normalize,
  readKeys,
  schema,
  type CriteriaConfig,
  type CriteriaItem,
  type Rule,
} from './schema';

/** A card has room for this many; beyond it, the first and a count. */
const MAX_SUMMARY_ITEMS = 3;

const optionLabel = (field: DataField | undefined, value: string) =>
  field?.options?.find((option) => option.value === value)?.label ?? value;

/** What a rule compares with, as text. Search lists hold ids, and a summary never asks the server for their names. */
function comparedText(
  field: DataField | undefined,
  { operator, value: compared, valueType, unit }: Rule,
  fields: FieldSource | undefined,
) {
  if (Array.isArray(compared)) {
    if (!compared.length) return '';
    return field?.options?.length
      ? compared.map((item) => optionLabel(field, item)).join(', ')
      : sprintf(
          /* translators: %d: number of selected items */ __('%d selected', 'yaymatik-automation-for-woocommerce'),
          compared.length,
        );
  }
  if (isRelative(operator)) {
    // Being typed: "0" isn't an amount yet.
    if (!/^[1-9]\d*$/.test(compared)) return '';
    const amount = Number(compared);
    return sprintf(
      unit === 'hours'
        ? /* translators: %d: number of hours */ _n(
            '%d hour',
            '%d hours',
            amount,
            'yaymatik-automation-for-woocommerce',
          )
        : /* translators: %d: number of days */ _n('%d day', '%d days', amount, 'yaymatik-automation-for-woocommerce'),
      amount,
    );
  }
  if (valueType === 'variable') return lookup(compared, fields)?.label ?? '';
  if (field?.valueType === 'money' && compared !== '' && !Number.isNaN(Number(compared))) {
    return `${window.yayMatikMeta.wc.currencySymbol}${compared}`;
  }
  return optionLabel(field, compared);
}

/** A field by key: at the step's place when known, else a data item's. */
const lookup = (key: string, fields: FieldSource | undefined) => (fields ? fields.field(key) : fieldByKey(key));

/** "Order total is greater than or equal to 500"; placeholders for the parts still missing. */
function describe(rule: Rule, fields: FieldSource | undefined) {
  const { field: key, operator } = rule;
  const field = lookup(key, fields);
  const shown = needsValue(operator) ? comparedText(field, rule, fields) : '';
  // "Custom field vip is equal to yes".
  const name = field?.type === 'meta' ? `${field.label} ${rule.key || PLACEHOLDER}` : field?.label;
  return sprintf(
    /* translators: 1: variable, 2: comparison, e.g. "is greater than", 3: value */
    __('%1$s %2$s %3$s', 'yaymatik-automation-for-woocommerce'),
    name ?? PLACEHOLDER,
    operatorLabels[operator] ?? PLACEHOLDER,
    shown ? value(shown) : needsValue(operator) ? PLACEHOLDER : '',
  ).trim();
}

/** Parts joined by "and" / "or"; past what a card has room for, the first and a count. */
function joined(parts: string[], match: CriteriaConfig['match']) {
  if (parts.length <= MAX_SUMMARY_ITEMS) return parts.join(` ${joinerText[match]} `);
  const more =
    match === 'any'
      ? /* translators: %d: how many more rules */ __('or %d more', 'yaymatik-automation-for-woocommerce')
      : /* translators: %d: how many more rules */ __('and %d more', 'yaymatik-automation-for-woocommerce');
  return `${parts[0]} ${sprintf(more, parts.length - 1)}`;
}

/** A rule, or "(A or B)" for a group of more than one. */
function describeItem(item: CriteriaItem, fields: FieldSource | undefined) {
  if (!isGroup(item)) return describe(item, fields);
  const inner = item.rules.filter((rule) => rule.field).map((rule) => describe(rule, fields));
  return inner.length > 1 ? `(${joined(inner, item.match)})` : inner[0];
}

/** The rules on one line, joined by "and" / "or"; blank until a rule has its variable. */
export function rulesSummary({ match, rules }: CriteriaConfig, fields: FieldSource | undefined) {
  if (rules.some((item) => isGroup(item) && !item.rules.some((rule) => rule.field))) {
    return missing(__('A group has no rules yet', 'yaymatik-automation-for-woocommerce'));
  }
  return joined(
    rules.filter((item) => isGroup(item) || item.field).map((item) => describeItem(item, fields)),
    match,
  );
}

export const criteriaStep = defineStep<CriteriaConfig>({
  id: 'condition',
  kind: 'condition',
  schema,
  defaults,
  normalize,
  // The variable on the left, and the one on the right when comparing two.
  uses: ({ rules }) =>
    readKeys(rules)
      // A fact, the loop's item or a step's output isn't a data item: `contextIssue` checks it.
      .filter((key) => !isContextKey(key))
      .map(itemOf),
  contextIssue: contextRulesIssue,
  inactivePlugin: inactiveRulePlugin,
  summaryValues: {
    rules: rulesSummary,
  },
  Form: CriteriaForm,
});
