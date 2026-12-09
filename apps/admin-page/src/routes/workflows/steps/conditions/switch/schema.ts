import * as v from 'valibot';
import { __, sprintf } from '@wordpress/i18n';

import { createId } from '../../../model/ids';
import type { StepHandleMeta } from '../../core/types';
import {
  emptyRule,
  inactiveRulePlugin,
  normalize as normalizeRules,
  schema as rulesSchema,
  type CriteriaConfig,
} from '../criteria/schema';

const DEFAULT = 'default';
export const MAX_CASES = 10;
const LABEL_MAX = 40;
const ID = /^[A-Za-z0-9_-]{1,200}$/;

export type SwitchCase = CriteriaConfig & { id: string; label: string };
export type SwitchConfig = { cases: SwitchCase[] };

export const emptyCase = (): SwitchCase => ({ id: createId('case'), label: '', match: 'all', rules: [emptyRule()] });

export const defaults = (): SwitchConfig => ({ cases: [emptyCase()] });

/** Mirrors PHP `SwitchCases::sanitize()`. */
export const normalize = (config: Record<string, unknown>): SwitchConfig => ({
  cases: (Array.isArray(config.cases) ? config.cases : []).map((item: Record<string, unknown>) => ({
    id: typeof item?.id === 'string' || typeof item?.id === 'number' ? String(item.id).trim() : '',
    label: typeof item?.label === 'string' ? item.label.trim() : '',
    ...normalizeRules(item && typeof item === 'object' ? item : {}),
  })),
});

/** Each case, then Otherwise. Mirrors PHP `SwitchCases::handles()`. */
export const handles = ({ cases }: SwitchConfig): StepHandleMeta[] => [
  ...cases.map((item, index) => ({
    id: item.id,
    label:
      item.label ||
      sprintf(
        /* translators: %d: case number, starting at 1 */
        __('Case %d', 'yaymatik-automation-for-woocommerce'),
        index + 1,
      ),
  })),
  { id: DEFAULT, label: __('Otherwise', 'yaymatik-automation-for-woocommerce') },
];

/** A case's id or name error, or null; its rules have their own. */
export function caseOwnError(item: SwitchCase, cases: SwitchCase[]): string | null {
  if (!ID.test(item.id) || item.id === DEFAULT || cases.filter((other) => other.id === item.id).length !== 1) {
    return __('Each case needs its own id.', 'yaymatik-automation-for-woocommerce');
  }
  if ([...item.label].length > LABEL_MAX) {
    return sprintf(
      /* translators: %d: most characters allowed */
      __('Use at most %d characters for a case name.', 'yaymatik-automation-for-woocommerce'),
      LABEL_MAX,
    );
  }
  return null;
}

/** A case's first error, or null. Mirrors PHP `SwitchCases::validate()` per case. */
function caseError(item: SwitchCase, cases: SwitchCase[]): string | null {
  const own = caseOwnError(item, cases);
  if (own) return own;
  const rules = v.safeParse(rulesSchema, { match: item.match, rules: item.rules });
  return rules.success ? null : rules.issues[0].message;
}

/** Too few or too many cases, or null. */
export function countError(cases: SwitchCase[]): string | null {
  if (!cases.length) return __('Add a case.', 'yaymatik-automation-for-woocommerce');
  return cases.length > MAX_CASES
    ? /* translators: %d: most cases allowed */
      sprintf(__('Use at most %d cases.', 'yaymatik-automation-for-woocommerce'), MAX_CASES)
    : null;
}

/** Mirrors PHP `SwitchCases::validate()`. */
export const schema = v.pipe(
  v.record(v.string(), v.unknown()),
  v.rawCheck(({ dataset, addIssue }) => {
    if (!dataset.typed) return;
    const cases = dataset.value.cases as SwitchCase[];
    const path: [v.ObjectPathItem] = [
      { type: 'object', origin: 'value', input: dataset.value, key: 'cases', value: cases },
    ];
    const error = countError(cases) ?? cases.map((item) => caseError(item, cases)).find(Boolean);
    if (error) addIssue({ message: error, path });
  }),
) as unknown as v.GenericSchema<SwitchConfig>;

/** The plugin, off now, whose data a case reads. Mirrors PHP `SwitchCases::inactive_plugin()`. */
export const inactiveCasePlugin = ({ cases }: SwitchConfig) =>
  cases.map((item) => inactiveRulePlugin(item)).find(Boolean) ?? null;
