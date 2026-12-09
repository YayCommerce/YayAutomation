import * as v from 'valibot';
import { __, sprintf } from '@wordpress/i18n';

import { createId } from '@/routes/workflows/model/ids';
import type { StepHandleMeta } from '@/routes/workflows/steps/core/types';

export const MIN_PATHS = 2;
export const MAX_PATHS = 5;
const LABEL_MAX = 40;
const ID = /^[A-Za-z0-9_-]{1,200}$/;

export type Variant = { id: string; label: string; weight: number };
export type AbSplitConfig = { variants: Variant[] };

export const newVariant = (): Variant => ({ id: createId('variant'), label: '', weight: 0 });

/** PHP `is_numeric( $weight ) ? $weight + 0 : 0`. */
const weightOf = (weight: unknown) =>
  (typeof weight === 'number' || (typeof weight === 'string' && weight.trim() !== '')) &&
  Number.isFinite(Number(weight))
    ? Number(weight)
    : 0;

/** Mirrors PHP `AbSplit::sanitize()`; a missing list is the catalog default, A / B at 50 each. */
export const normalize = (config: Record<string, unknown>): AbSplitConfig => ({
  variants: Array.isArray(config.variants)
    ? config.variants.map((item: Record<string, unknown>) => ({
        id: typeof item?.id === 'string' || typeof item?.id === 'number' ? String(item.id).trim() : '',
        label: typeof item?.label === 'string' ? item.label.trim() : '',
        weight: weightOf(item?.weight),
      }))
    : (structuredClone(window.yayMatikMeta.automation.steps.ab_split?.fields[0]?.default ?? []) as Variant[]),
});

/** Each path, in order. Mirrors PHP `AbSplit::handles()`. */
export const handles = ({ variants }: AbSplitConfig): StepHandleMeta[] =>
  variants.map((variant, index) => ({
    id: variant.id,
    label:
      variant.label ||
      sprintf(
        /* translators: %d: path number, starting at 1 */
        __('Path %d', 'yaymatik-automation-for-woocommerce'),
        index + 1,
      ),
  }));

/** A path's own error, or null. */
export function variantError(variant: Variant, variants: Variant[]): string | null {
  if (!ID.test(variant.id) || variants.filter((other) => other.id === variant.id).length !== 1) {
    return __('Each path needs its own id.', 'yaymatik-automation-for-woocommerce');
  }
  if ([...variant.label].length > LABEL_MAX) {
    return sprintf(
      /* translators: %d: most characters allowed */
      __('Use at most %d characters for a path name.', 'yaymatik-automation-for-woocommerce'),
      LABEL_MAX,
    );
  }
  if (!Number.isInteger(variant.weight) || variant.weight < 1 || variant.weight > 99) {
    return __('Each share is a whole number from 1 to 99.', 'yaymatik-automation-for-woocommerce');
  }
  return null;
}

export const totalOf = (variants: Variant[]) => variants.reduce((sum, variant) => sum + variant.weight, 0);

/** Too few or too many paths, or null. */
export const countError = (variants: Variant[]) =>
  variants.length < MIN_PATHS || variants.length > MAX_PATHS
    ? sprintf(
        /* translators: 1: fewest paths, 2: most paths */
        __('Use %1$d to %2$d paths.', 'yaymatik-automation-for-woocommerce'),
        MIN_PATHS,
        MAX_PATHS,
      )
    : null;

/** The split's error, or null. Mirrors PHP `AbSplit::validate()`. */
function splitError({ variants }: AbSplitConfig): string | null {
  const count = countError(variants);
  if (count) return count;
  const own = variants.map((variant) => variantError(variant, variants)).find(Boolean);
  if (own) return own;
  return totalOf(variants) === 100
    ? null
    : __('The shares must add up to 100%.', 'yaymatik-automation-for-woocommerce');
}

export const schema = v.pipe(
  v.record(v.string(), v.unknown()),
  v.rawCheck(({ dataset, addIssue }) => {
    if (!dataset.typed) return;
    const error = splitError(dataset.value as AbSplitConfig);
    if (error) {
      addIssue({
        message: error,
        path: [
          { type: 'object', origin: 'value', input: dataset.value, key: 'variants', value: dataset.value.variants },
        ],
      });
    }
  }),
) as unknown as v.GenericSchema<AbSplitConfig>;
