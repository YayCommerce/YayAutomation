import { useState } from 'react';
import { Info } from 'lucide-react';
import type * as v from 'valibot';
import { __ } from '@wordpress/i18n';

import { Alert, AlertDescription } from '@/components/ui/alert';
import { TagsInput } from '@/components/ui/tags-input';
import { defineStep } from '@/routes/workflows/steps/core/defineStep';
import { schemaFromFields } from '@/routes/workflows/steps/core/fields/catalogSchema';
import { ConfigField } from '@/routes/workflows/steps/core/fields/ConfigField';
import { StepForm, type DrawnField } from '@/routes/workflows/steps/core/fields/StepForm';
import type { Config, StepFormProps } from '@/routes/workflows/steps/core/types';
import { httpDetail, HttpRunDetail } from '../send-http-request/RunDetail';

type MailchimpStepId = 'add_mailchimp_contact' | 'add_mailchimp_tags';

/** PHP `MailchimpAction::clean_tags()`: trimmed, cut to 100 characters, no blanks or repeats in any case, at most 50. */
export const cleanTags = (tags: string[]) => {
  const clean: string[] = [];
  for (const raw of tags) {
    const tag = raw.trim().slice(0, 100).trim();
    if (tag && clean.length < 50 && !clean.some((kept) => kept.toLowerCase() === tag.toLowerCase())) clean.push(tag);
  }
  return clean;
};

/** `tags`, stored as a list of names (PHP `Field::inputs`), as chips. */
function TagsWidget({ field, id, value, onChange, invalid, errors }: DrawnField & { id: string }) {
  return (
    <ConfigField label={field.label} htmlFor={id} description={field.help} errors={errors}>
      <TagsInput
        id={id}
        value={Array.isArray(value) ? (value as string[]) : []}
        onValueChange={(tags) => onChange(cleanTags(tags))}
        placeholder={__('Add a tag', 'yaymatik-automation-for-woocommerce')}
        aria-invalid={invalid}
      />
    </ConfigField>
  );
}

const mailchimpForm = (id: MailchimpStepId) =>
  function MailchimpForm({ config, onChange }: StepFormProps<Config>) {
    const catalog = window.yayMatikMeta.automation.steps[id]!;
    const [checks] = useState(() => schemaFromFields(catalog.fields, catalog.label) as v.GenericSchema<Config>);
    return (
      <StepForm
        fields={catalog.fields}
        schema={checks}
        config={config}
        onChange={onChange}
        own={{ tags: TagsWidget }}
      />
    );
  };

/** PHP `MailchimpAction::precheck()`, and `AddBrevoContact::run()`'s skip. */
export function ConsentNote() {
  return (
    <Alert variant="muted">
      <Info aria-hidden />
      <AlertDescription>
        {__(
          'Customers who unsubscribed from your store’s emails skip this step and the run goes on.',
          'yaymatik-automation-for-woocommerce',
        )}
      </AlertDescription>
    </Alert>
  );
}

const mailchimpStep = (id: MailchimpStepId) =>
  defineStep({
    id,
    kind: 'action',
    Form: mailchimpForm(id),
    Footer: ConsentNote,
    result: (step, _run, summary) => httpDetail(step)?.line ?? summary,
    Detail: HttpRunDetail,
  });

export const addMailchimpContactStep = () => mailchimpStep('add_mailchimp_contact');
export const addMailchimpTagsStep = () => mailchimpStep('add_mailchimp_tags');
