import type { StepId } from '@yaymatik/types';
import { __, sprintf } from '@wordpress/i18n';

import type { StepFieldMeta } from '@/types/localize';
import { pathLabel, type FieldSource } from './data';
import { PLACEHOLDER, value } from './marks';
import { fillTemplate, parseTemplate } from './template';
import type { Config } from './types';

/** Writes one summary placeholder for a step: returns marked text (`value()`, `PLACEHOLDER`); blank → `PLACEHOLDER`. */
export type SummaryValues<TConfig> = Partial<
  Record<Extract<keyof TConfig, string>, (config: TConfig, fields?: FieldSource) => string>
>;

/** "A", "A or B", "A, B or C". */
function orList(values: string[]) {
  if (values.length < 2) return values.join('');
  return sprintf(
    /* translators: 1: comma-separated list, 2: the last item */ __(
      '%1$s or %2$s',
      'yaymatik-automation-for-woocommerce',
    ),
    values.slice(0, -1).join(', '),
    values[values.length - 1],
  );
}

/**
 * Text with each merge tag as the name of what it reads at the step: "Order {{ order.number }}" → "Order
 * Order number". A malformed tag or a path nothing there defines stays as typed.
 */
export const variableNames = (text: string, at?: FieldSource) =>
  parseTemplate(text)
    .map((token) => {
      if (token.type === 'text') return token.text;
      return (token.error === null && (at ? at.label(token.path) : pathLabel(token.path))) || token.raw;
    })
    .join('');

/** An option's label; a value no longer in the list reads as itself. */
export const optionLabel = (field: Pick<StepFieldMeta, 'options'>, raw: unknown) =>
  field.options?.find((option) => option.value === raw)?.label ?? String(raw);

/** A field's value as plain card text: option labels, lists joined, whitespace collapsed, merge tags by name. */
function fieldText(field: StepFieldMeta, raw: unknown, at?: FieldSource): string {
  const names = (text: string) => (field.variables ? variableNames(text, at) : text);
  if (raw === undefined || raw === null) return '';
  switch (field.type) {
    case 'select':
      if (field.remote) return (raw as { label?: string }).label ?? '';
      return raw === '' ? '' : optionLabel(field, raw);
    case 'multiselect':
      return Array.isArray(raw) ? orList(raw.map((item) => optionLabel(field, item))) : '';
    case 'emails':
      return names(
        String(raw)
          .split(',')
          .map((email) => email.trim())
          .filter(Boolean)
          .join(', '),
      );
    default:
      return typeof raw === 'object' ? '' : names(String(raw).replace(/\s+/g, ' ').trim());
  }
}

/**
 * Card text from PHP's summary template (`Step::summary()`, e.g. "Set to {{ config.status }}"):
 * each `{{ config.<key> }}` becomes that field's value in bold, or the italic "Not set" when blank.
 * A blank multiselect means "any", so it shows its placeholder (e.g. "Any status") instead.
 * `values` writes keys a field can't describe on its own (a condition's rules).
 */
export function renderSummary<TConfig extends Config>(
  template: string,
  fields: StepFieldMeta[],
  config: TConfig,
  values: SummaryValues<TConfig> = {},
  at?: FieldSource,
) {
  return fillTemplate(template, (name) => {
    if (!name.startsWith('config.')) return undefined;
    const key = name.slice('config.'.length);
    // Own keys only: `{{ config.constructor }}` must not reach Object.prototype.
    const custom = Object.hasOwn(values, key) ? values[key as Extract<keyof TConfig, string>] : undefined;
    if (custom) return custom(config, at) || PLACEHOLDER;
    const field = fields.find((f) => f.key === key);
    if (!field) return undefined;
    const text = fieldText(field, config[key], at);
    return value(text || (field.type === 'multiselect' ? (field.placeholder ?? '') : ''));
  });
}

/** A select's label from the catalog, e.g. a role's name; a value gone since reads as itself. */
export const catalogLabel = (stepId: StepId, key: string, raw: string) => {
  const field = window.yayMatikMeta.automation.steps[stepId]?.fields.find((f) => f.key === key);
  return field ? optionLabel(field, raw) : raw;
};
