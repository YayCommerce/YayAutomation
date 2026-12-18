import * as v from 'valibot';
import { __, sprintf } from '@wordpress/i18n';

import { dataItems, type DataField } from '../../core/data';

export const MAX_INPUTS = 10;
export const LABEL_MAX = 60;
const KEY_MAX = 30;
const DEFAULT_MAX = 1000;
const KEY = /^[a-z][a-z0-9_]*$/;

export type InputType = 'text' | 'number' | 'boolean' | 'email';

export interface CalledByInput {
  key: string;
  label: string;
  type: InputType;
  required: boolean;
  default: string;
}

export type CalledByConfig = { inputs: CalledByInput[] };

export const inputTypeLabels: Record<InputType, string> = {
  text: __('Text', 'yaymatik-automation-for-woocommerce'),
  number: __('Number', 'yaymatik-automation-for-woocommerce'),
  boolean: __('Yes / no', 'yaymatik-automation-for-woocommerce'),
  email: __('Email', 'yaymatik-automation-for-woocommerce'),
};

const reserved = (key: string) => key === 'email' || key.endsWith('_id') || dataItems.some((item) => item.id === key);

/** A key for an input's label. Mirrors PHP `CalledBy::key_for()`; shared cases in tests/fixtures/variables.json. */
export function inputKey(label: string, taken: string[]): string {
  // PHP `remove_accents()` also maps these; NFD alone leaves them.
  const plain = label
    .replace(/[đĐ]/g, 'd')
    .replace(/[øØ]/g, 'o')
    .replace(/[łŁ]/g, 'l')
    .replace(/[æÆ]/g, 'ae')
    .replace(/[œŒ]/g, 'oe')
    .replace(/ß/g, 'ss')
    .replace(/[þÞ]/g, 'th')
    .normalize('NFD')
    .replace(/[̀-ͯ]/g, '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '');
  let base = plain;
  if (base === '') base = 'input';
  else if (!/^[a-z]/.test(base)) base = `input_${base}`;
  let key = base.slice(0, KEY_MAX).replace(/_+$/, '');
  for (let n = 1; reserved(key) || taken.includes(key); n++) {
    const suffix = `_${n}`;
    key = base.slice(0, KEY_MAX - suffix.length).replace(/_+$/, '') + suffix;
  }
  return key;
}

const text = (value: unknown) => (typeof value === 'string' || typeof value === 'number' ? String(value).trim() : '');
const oneLine = (value: string) => value.replace(/\s+/g, ' ').trim();

export const emptyInput = (): CalledByInput => ({ key: '', label: '', type: 'text', required: false, default: '' });

export const defaults = (): CalledByConfig => ({ inputs: [] });

/** Mirrors PHP `CalledBy::sanitize()`: a missing key is made from the label. */
export function normalize(config: Record<string, unknown>): CalledByConfig {
  const entries = (Array.isArray(config.inputs) ? config.inputs : []).filter(
    (entry): entry is Record<string, unknown> => !!entry && typeof entry === 'object' && !Array.isArray(entry),
  );
  const taken = entries.map((entry) => text(entry.key).toLowerCase());
  return {
    inputs: entries.map((entry, i) => {
      const label = [...oneLine(text(entry.label))].slice(0, LABEL_MAX).join('');
      let key = text(entry.key).toLowerCase();
      if (key === '') {
        key = inputKey(label, taken);
        taken[i] = key;
      }
      const type = text(entry.type) as InputType;
      return {
        key,
        label,
        type: Object.hasOwn(inputTypeLabels, type) ? type : 'text',
        required: !!entry.required,
        default: [...oneLine(text(entry.default))].slice(0, DEFAULT_MAX).join(''),
      };
    }),
  };
}

/** Whether a default fits its type. Mirrors PHP `CalledBy::coerce()`. */
function fits(input: CalledByInput): boolean {
  const value = input.default;
  if (input.type === 'number')
    return /^[+-]?(\d+\.?\d*|\.\d+)(e[+-]?\d+)?$/i.test(value) && Number.isFinite(Number(value));
  if (input.type === 'boolean')
    return ['yes', 'no', 'true', 'false', '1', '0', 'on', 'off'].includes(value.toLowerCase());
  if (input.type === 'email') return /^[^\s@.-][^\s@]*@[^\s@.-][^\s@]*\.[^\s@.]+$/.test(value) && !value.includes('..');
  return true;
}

/** An input's first problem, or null. Mirrors PHP `CalledBy::validate()`. */
export function inputError(input: CalledByInput, inputs: CalledByInput[]): string | null {
  if (input.label === '') return __('Give every input a name.', 'yaymatik-automation-for-woocommerce');
  if (
    !KEY.test(input.key) ||
    input.key.length > KEY_MAX ||
    reserved(input.key) ||
    inputs.filter((other) => other.key === input.key).length !== 1
  ) {
    /* translators: %s: an input's name */
    return sprintf(
      __('The input “%s” has a key that can’t be used.', 'yaymatik-automation-for-woocommerce'),
      input.label,
    );
  }
  if (input.default !== '' && !fits(input)) {
    /* translators: %s: an input's name */
    return sprintf(__('The default of “%s” doesn’t fit its type.', 'yaymatik-automation-for-woocommerce'), input.label);
  }
  return null;
}

/** Too many inputs, or null. */
export const countError = (inputs: CalledByInput[]) =>
  inputs.length > MAX_INPUTS
    ? /* translators: %d: most inputs allowed */
      sprintf(__('Declare at most %d inputs.', 'yaymatik-automation-for-woocommerce'), MAX_INPUTS)
    : null;

/** Mirrors PHP `CalledBy::validate()`. */
export const schema = v.pipe(
  v.record(v.string(), v.unknown()),
  v.rawCheck(({ dataset, addIssue }) => {
    if (!dataset.typed) return;
    const { inputs } = normalize(dataset.value);
    const path: [v.ObjectPathItem] = [
      { type: 'object', origin: 'value', input: dataset.value, key: 'inputs', value: dataset.value.inputs },
    ];
    const error = countError(inputs) ?? inputs.map((input) => inputError(input, inputs)).find(Boolean);
    if (error) addIssue({ message: error, path });
  }),
) as unknown as v.GenericSchema<CalledByConfig>;

/** The trigger's facts for these inputs, keyed `trigger.<key>`. Mirrors PHP `CalledBy::facts()`. */
export const facts = ({ inputs }: CalledByConfig): DataField[] =>
  inputs
    .filter((input) => input.label !== '')
    .map((input) => {
      const type = input.type === 'number' ? 'number' : input.type === 'boolean' ? 'boolean' : 'string';
      return { key: `trigger.${input.key}`, label: input.label, type, valueType: type, conditional: true };
    });
