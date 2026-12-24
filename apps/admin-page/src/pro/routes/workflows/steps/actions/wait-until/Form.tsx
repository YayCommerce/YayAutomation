import { useForm } from '@tanstack/react-form';
import { __ } from '@wordpress/i18n';

import { FieldGroup } from '@/components/ui/field';
import { TimeInput } from '@/components/ui/time-input';
import { ConfigField } from '@/routes/workflows/steps/core/fields/ConfigField';
import { useMarkInvalid } from '@/routes/workflows/steps/core/fields/feedback';
import { MultiSelect } from '@/routes/workflows/steps/core/fields/MultiSelect';
import { useValidateOnMount } from '@/routes/workflows/steps/core/fields/useValidateOnMount';
import type { StepFormProps } from '@/routes/workflows/steps/core/types';
import { schema, type WaitUntilConfig } from './schema';

const field = (key: string) => window.yayMatikMeta.automation.steps.wait_until?.fields.find((f) => f.key === key);

/** Labels and help come from includes/Pro/Workflow/Actions/WaitUntil.php `fields()`; the time is the kit's `TimeInput`. */
export function WaitUntilForm({ config, onChange }: StepFormProps<WaitUntilConfig>) {
  const form = useForm({
    defaultValues: config,
    validators: { onChange: schema },
    listeners: { onChange: ({ formApi }) => onChange(formApi.state.values) },
  });
  useValidateOnMount(form);
  const markInvalid = useMarkInvalid();
  const timeField = field('time');
  const daysField = field('weekdays');

  return (
    <FieldGroup>
      <form.Field name="time">
        {(time) => (
          <ConfigField
            label={timeField?.label ?? ''}
            htmlFor="step-field-time"
            description={timeField?.help}
            errors={time.state.meta.errors}
          >
            {/* A wrapper, so the Field's child width rule sizes it, not the 160px control. */}
            <div>
              <TimeInput
                id="step-field-time"
                pickerLabel={__('Choose a time', 'yaymatik-automation-for-woocommerce')}
                value={time.state.value}
                onChange={(event) => time.handleChange(event.target.value)}
                onBlur={time.handleBlur}
                aria-invalid={markInvalid(time.state.meta)}
              />
            </div>
          </ConfigField>
        )}
      </form.Field>
      <form.Field name="weekdays">
        {(days) => (
          <ConfigField
            label={daysField?.label ?? ''}
            htmlFor="step-field-weekdays"
            description={daysField?.help}
            errors={days.state.meta.errors}
          >
            <MultiSelect
              id="step-field-weekdays"
              options={daysField?.options ?? []}
              value={days.state.value}
              onChange={days.handleChange}
              placeholder={daysField?.placeholder ?? ''}
              invalid={markInvalid(days.state.meta)}
            />
          </ConfigField>
        )}
      </form.Field>
    </FieldGroup>
  );
}
