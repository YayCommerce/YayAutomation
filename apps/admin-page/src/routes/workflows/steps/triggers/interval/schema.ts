import * as v from 'valibot';
import { __ } from '@wordpress/i18n';

import { schemaFromFields } from '../../core/fields/catalogSchema';
import { TIME } from '../../core/time';

export type IntervalConfig = {
  unit: string;
  every_minutes: string;
  every_hours: string;
  every_days: string;
  time: string;
  weekdays: string[];
};

const catalog = window.yayMatikMeta.automation.steps.interval;

/** A value of a select, else the field's default: PHP `Field::sanitize()` reads a choice outside the list that way. */
function choice(key: string, raw: unknown): string {
  const field = catalog?.fields.find((f) => f.key === key);
  const values = (field?.options ?? []).map((option) => option.value);
  return values.includes(String(raw)) ? String(raw) : String(field?.default ?? '');
}

/** PHP `sanitize()`: a missing time stays blank, an issue, never the 09:00 a new step starts at. */
export const normalize = (config: Record<string, unknown>): IntervalConfig => ({
  unit: choice('unit', config.unit),
  every_minutes: choice('every_minutes', config.every_minutes),
  every_hours: choice('every_hours', config.every_hours),
  every_days: choice('every_days', config.every_days),
  time: typeof config.time === 'string' ? config.time.trim() : '',
  weekdays: Array.isArray(config.weekdays) ? config.weekdays.map(String) : [],
});

/** PHP `Interval::validate()`: a time not in 'HH:MM', and days of the week on an "every 2 days or more" schedule. */
export const schema = v.pipe(
  v.record(v.string(), v.unknown()),
  v.rawCheck(({ dataset, addIssue }) => {
    if (!dataset.typed || dataset.value.unit !== 'days') return;
    const path = (key: string): [v.IssuePathItem] => [
      { type: 'object', origin: 'value', input: dataset.value, key, value: dataset.value[key] },
    ];
    if (!TIME.test(String(dataset.value.time ?? ''))) {
      addIssue({ message: __('Enter a time, e.g. 09:00.', 'yaymatik-automation-for-woocommerce'), path: path('time') });
    } else if (
      Array.isArray(dataset.value.weekdays) &&
      dataset.value.weekdays.length &&
      String(dataset.value.every_days) !== '1'
    ) {
      addIssue({
        message: __('Choose days of the week only when it repeats every 1 day.', 'yaymatik-automation-for-woocommerce'),
        path: path('weekdays'),
      });
    }
  }),
  schemaFromFields(catalog?.fields ?? [], catalog?.label ?? ''),
) as unknown as v.GenericSchema<IntervalConfig>;
