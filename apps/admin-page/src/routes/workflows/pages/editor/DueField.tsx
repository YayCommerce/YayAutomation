import { useState } from 'react';
import type { DueSetting, DueWhen } from '@yaymatik/types';
import { __, sprintf } from '@wordpress/i18n';

import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { dueChoiceLabel } from '../../model/due';
import { ConfigField } from '../../steps/core/fields/ConfigField';
import { useShowErrors } from '../../steps/core/fields/feedback';

const toDays = (text: string) => (/^\d+$/.test(text.trim()) ? Number(text.trim()) : undefined);

/** A due-date trigger's timing: a number of days and before / after, or on the day. Stored as `data.due`. */
export function DueField({
  meta,
  value,
  error,
  onChange,
}: {
  meta: { label: string; when: DueWhen[] };
  value: DueSetting | undefined;
  /** The server's or the validator's issue about the timing. */
  error?: string;
  onChange: (due: DueSetting | undefined) => void;
}) {
  const showErrors = useShowErrors();
  // As typed, so an empty or half-typed box stays while the stored value has no days.
  const [text, setText] = useState(value?.days === undefined ? '' : String(value.days));
  const days = toDays(text) ?? 0;
  const when = value?.when;
  const change = (next: DueWhen, typed: string) =>
    onChange(next === 'on' ? { when: 'on' } : { when: next, ...(toDays(typed) ? { days: toDays(typed) } : {}) });

  return (
    <ConfigField
      label={__('When', 'yaymatik-automation-for-woocommerce')}
      htmlFor={when === 'on' ? 'step-due-when' : 'step-due-days'}
      description={sprintf(
        /* translators: %s: what is due, e.g. "Reward expiry" */
        __('Counted in whole days from %s. Runs start at 8:00 store time.', 'yaymatik-automation-for-woocommerce'),
        meta.label,
      )}
      errors={[error ? { message: error } : undefined]}
    >
      <div className="flex gap-2">
        {when !== 'on' && (
          <Input
            id="step-due-days"
            inputMode="numeric"
            className="w-24"
            aria-label={__('Days', 'yaymatik-automation-for-woocommerce')}
            value={text}
            onChange={(event) => {
              setText(event.target.value);
              if (when) change(when, event.target.value);
            }}
            aria-invalid={showErrors && !!error}
          />
        )}
        <Select value={when ?? ''} onValueChange={(next) => change(next as DueWhen, text)}>
          <SelectTrigger
            id="step-due-when"
            className="flex-1"
            aria-label={__('Before, on or after', 'yaymatik-automation-for-woocommerce')}
            aria-invalid={showErrors && !!error && !when}
          >
            <SelectValue placeholder={__('Choose…', 'yaymatik-automation-for-woocommerce')} />
          </SelectTrigger>
          <SelectContent>
            {meta.when.map((choice) => (
              <SelectItem key={choice} value={choice}>
                {dueChoiceLabel(choice, days)}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      </div>
    </ConfigField>
  );
}
