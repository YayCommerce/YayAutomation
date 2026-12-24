import * as v from 'valibot';

import type { DataField } from '@/routes/workflows/steps/core/data';
import type { LearnedField } from '../../../../integrations/hooks.query';

export type WebhookReceivedConfig = { fields: LearnedField[] };

const MAX = 50;
const DEPTH = 5;
const SAMPLE_MAX = 100;
const SEGMENT = /^[A-Za-z0-9_-]+$/;
const TYPES: LearnedField['type'][] = ['text', 'number', 'boolean', 'email'];

export const defaults = (): WebhookReceivedConfig => ({ fields: [] });

const validKey = (key: string) => {
  const segments = key.split('.');
  return segments.length <= DEPTH && segments.every((segment) => SEGMENT.test(segment));
};

/** Mirrors PHP `LearnedFields::sanitize()`. */
export function normalize(config: Record<string, unknown>): WebhookReceivedConfig {
  const fields: LearnedField[] = [];
  for (const entry of Array.isArray(config.fields) ? config.fields : []) {
    const field = entry && typeof entry === 'object' ? (entry as Record<string, unknown>) : {};
    const key = typeof field.key === 'string' ? field.key : '';
    if (fields.length >= MAX || !validKey(key) || fields.some((known) => known.key === key)) continue;
    const type = TYPES.includes(field.type as LearnedField['type']) ? (field.type as LearnedField['type']) : 'text';
    const sample = ['string', 'number', 'boolean'].includes(typeof field.sample) ? String(field.sample) : '';
    fields.push({ key, type, sample: [...sample].slice(0, SAMPLE_MAX).join('') });
  }
  return { fields };
}

export const schema = v.record(v.string(), v.unknown()) as unknown as v.GenericSchema<WebhookReceivedConfig>;

/** The learned fields, keyed `trigger.<key>`. Mirrors PHP `LearnedFields::facts()`. */
export const facts = ({ fields }: WebhookReceivedConfig): DataField[] =>
  fields.map((field) => {
    const type = field.type === 'number' ? 'number' : field.type === 'boolean' ? 'boolean' : 'string';
    return { key: `trigger.${field.key}`, label: field.key, type, valueType: type, conditional: true };
  });
