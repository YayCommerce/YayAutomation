import * as v from 'valibot';
import { __, sprintf } from '@wordpress/i18n';

import { defineStep } from '../../core/defineStep';
import { schemaFromFields } from '../../core/fields/catalogSchema';
import { value } from '../../core/marks';

const REASON_MAX = 200;

const catalog = window.yayMatikMeta.automation.steps.stop;
// The reason field's placeholder is PHP `Stop::default_reason()`, what a run with no reason ends with.
const defaultReason = catalog?.fields.find((field) => field.key === 'reason')?.placeholder ?? '';

/** PHP `Stop::validate()`: the reason's length, then the field checks. */
const schema = v.pipe(
  v.record(v.string(), v.unknown()),
  v.rawCheck(({ dataset, addIssue }) => {
    // PHP `mb_strlen()`: code points.
    if (!dataset.typed || [...String(dataset.value.reason ?? '').trim()].length <= REASON_MAX) return;
    addIssue({
      /* translators: %d: most characters allowed */
      message: sprintf(
        __('Use at most %d characters for the reason.', 'yaymatik-automation-for-woocommerce'),
        REASON_MAX,
      ),
      path: [{ type: 'object', origin: 'value', input: dataset.value, key: 'reason', value: dataset.value.reason }],
    });
  }),
  schemaFromFields(catalog?.fields ?? [], catalog?.label ?? ''),
);

/** Form comes from includes/Workflow/Actions/Stop.php `fields()`. */
export const stopStep = defineStep({
  id: 'stop',
  kind: 'action',
  schema,
  summaryValues: { reason: (config) => value(String(config.reason ?? '').trim() || defaultReason) },
});
