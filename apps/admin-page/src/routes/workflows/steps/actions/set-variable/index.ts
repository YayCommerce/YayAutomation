import * as v from 'valibot';
import { __, sprintf } from '@wordpress/i18n';

import { defineStep } from '../../core/defineStep';
import { schemaFromFields } from '../../core/fields/catalogSchema';
import { parseTemplate } from '../../core/template';

const NAME_MAX = 40;

/** PHP `is_numeric()` on a trimmed string. */
const NUMERIC = /^[+-]?(\d+\.?\d*|\.\d+)(e[+-]?\d+)?$/i;

type SetVariableConfig = { name: string; type: 'text' | 'number' | 'money'; value: string };

const catalog = window.yayMatikMeta.automation.steps.set_variable;

const at = (config: Record<string, unknown>, key: string): [v.ObjectPathItem] => [
  { type: 'object', origin: 'value', input: config, key, value: config[key] },
];

/** The value is one well-formed tag without filters, or a number. Mirrors PHP `SetVariable::validate()`. */
function numberIssue(value: string) {
  const tokens = parseTemplate(value.trim());
  const [only] = tokens;
  if (tokens.length === 1 && only.type === 'tag' && only.error === null) return only.filters.length > 0;
  // A blank value is the field's own issue.
  return value.trim() !== '' && !NUMERIC.test(value.trim());
}

const schema = v.pipe(
  schemaFromFields(catalog?.fields ?? [], catalog?.label ?? ''),
  v.rawCheck(({ dataset, addIssue }) => {
    if (!dataset.typed) return;
    const config = dataset.value;
    // PHP `mb_strlen()` of the trimmed name: code points.
    if ([...String(config.name ?? '').trim()].length > NAME_MAX) {
      addIssue({
        /* translators: %d: most characters allowed */
        message: sprintf(
          __('Use at most %d characters for the name.', 'yaymatik-automation-for-woocommerce'),
          NAME_MAX,
        ),
        path: at(config, 'name'),
      });
    } else if (config.type !== 'text' && numberIssue(String(config.value ?? ''))) {
      addIssue({
        message: __('Enter a number or one variable.', 'yaymatik-automation-for-woocommerce'),
        path: at(config, 'value'),
      });
    }
  }),
) as unknown as v.GenericSchema<SetVariableConfig>;

/** Form and field checks come from includes/Workflow/Actions/SetVariable.php `fields()`. */
export const setVariableStep = defineStep<SetVariableConfig>({
  id: 'set_variable',
  kind: 'action',
  schema,
  outputs: ({ name, type }) => [
    {
      key: 'value',
      label: name.trim() || __('Value', 'yaymatik-automation-for-woocommerce'),
      type: type === 'money' ? 'money' : type === 'number' ? 'number' : 'string',
    },
  ],
});
