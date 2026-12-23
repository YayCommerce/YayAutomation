import * as v from 'valibot';
import { __, sprintf } from '@wordpress/i18n';

import type { StepOutputMeta } from '@/types/localize';
import { schemaFromFields } from '@/routes/workflows/steps/core/fields/catalogSchema';
import type { LearnedField } from '../../../../integrations/hooks.query';
import { normalize as normalizeLearned } from '../../triggers/webhook-received/schema';

export const STEP_ID = 'send_http_request';

/** Output key prefix of a learned response field. Mirrors PHP `SendHttpRequest::FIELD_PREFIX`. */
export const FIELD_PREFIX = 'body_';

const MAX_HEADERS = 20;
const HEADER_NAME = /^[A-Za-z0-9!#$%&'*+.^_`|~-]+$/;
// The address up to its path is typed, never a variable. Mirrors PHP `SendHttpRequest::TYPED_HOST`.
const TYPED_HOST = /^https?:\/\/[^/?#{}\s]+(?:[/?#]|$)/i;

export interface HttpHeader {
  name: string;
  value: string;
}

export interface SendHttpRequestConfig {
  method: string;
  url: string;
  account: number | null;
  body: 'all' | 'custom' | 'none';
  json: string;
  headers: HttpHeader[];
  fields: LearnedField[];
  [key: string]: unknown;
}

const catalog = () => window.yayMatikMeta.automation.steps[STEP_ID]!;

const text = (raw: unknown) => (typeof raw === 'string' || typeof raw === 'number' ? String(raw) : '');

/** Mirrors PHP `SendHttpRequest::clean_headers()`. */
function cleanHeaders(raw: unknown): HttpHeader[] {
  const headers: HttpHeader[] = [];
  for (const row of Array.isArray(raw) ? raw : []) {
    const entry = row && typeof row === 'object' ? (row as Record<string, unknown>) : {};
    const name = text(entry.name).trim();
    // PHP `Field::single_line()`.
    const value = text(entry.value)
      // eslint-disable-next-line no-control-regex -- the control characters PHP drops.
      .replace(/[\x00-\x08\x0B-\x1F\x7F]/g, '')
      .replace(/[\r\n\t]+/g, ' ')
      .trim();
    if ((name || value) && headers.length < MAX_HEADERS) headers.push({ name, value });
  }
  return headers;
}

/** Mirrors PHP `SendHttpRequest::sanitize()`. */
export function normalize(config: Record<string, unknown>): SendHttpRequestConfig {
  const fields = catalog().fields;
  const base = Object.fromEntries(
    fields.map((field) => [
      field.key,
      field.key in config ? config[field.key] : structuredClone(field.default ?? null),
    ]),
  );
  return {
    ...base,
    headers: cleanHeaders(config.headers),
    fields: normalizeLearned({ fields: config.fields }).fields.filter((field) => !field.key.includes('.')),
  } as SendHttpRequestConfig;
}

/** Mirrors PHP `SendHttpRequest::body_kind()`: GET sends none. */
const bodyKind = (config: SendHttpRequestConfig) => (config.method === 'GET' ? 'none' : config.body);

export const headerNameValid = (name: string) => HEADER_NAME.test(name);

/** Its fields' checks, then PHP `SendHttpRequest::validate()`'s own. */
export const schema = () =>
  v.pipe(
    schemaFromFields(catalog().fields, catalog().label),
    v.rawCheck(({ dataset, addIssue }) => {
      if (!dataset.typed || dataset.issues) return;
      const config = dataset.value as SendHttpRequestConfig;
      const path = (key: string): [v.ObjectPathItem] => [
        { type: 'object', origin: 'value', input: config, key, value: config[key] },
      ];
      if (!TYPED_HOST.test(String(config.url ?? ''))) {
        addIssue({
          message: __(
            'Enter a URL that starts with https://. Type the address itself, not a variable.',
            'yaymatik-automation-for-woocommerce',
          ),
          path: path('url'),
        });
        return;
      }
      if (bodyKind(config) === 'custom' && !parses(String(config.json ?? '').replace(/\{\{[\s\S]*?\}\}/g, '0'))) {
        addIssue({
          message: __(
            'This isn’t valid JSON. Check the quotes, commas and brackets.',
            'yaymatik-automation-for-woocommerce',
          ),
          path: path('json'),
        });
        return;
      }
      if (cleanHeaders(config.headers).some((header) => !headerNameValid(header.name))) {
        addIssue({
          message: __(
            'Enter header names with no spaces, for example X-Source.',
            'yaymatik-automation-for-woocommerce',
          ),
          path: path('headers'),
        });
      }
    }),
  ) as unknown as v.GenericSchema<SendHttpRequestConfig>;

const parses = (json: string) => {
  try {
    JSON.parse(json);
    return true;
  } catch {
    return false;
  }
};

/** Mirrors PHP `SendHttpRequest::outputs()`. */
export const outputs = (config: SendHttpRequestConfig): StepOutputMeta[] => [
  { key: 'status', label: __('Response status', 'yaymatik-automation-for-woocommerce'), type: 'number' },
  ...config.fields.map((field) => ({
    key: `${FIELD_PREFIX}${field.key}`,
    /* translators: %s: a field of the response, e.g. "id" */
    label: sprintf(__('Response %s', 'yaymatik-automation-for-woocommerce'), field.key),
    type: field.type === 'number' ? 'number' : field.type === 'boolean' ? 'boolean' : 'string',
  })),
];

/** `crm.example.test/api/leads`: host and path. Mirrors PHP `OutgoingRequest::short_url()`. */
export const shortUrl = (url: string) =>
  url
    .trim()
    .replace(/^https?:\/\//i, '')
    .replace(/[?#].*$/s, '')
    .replace(/\/+$/, '');
