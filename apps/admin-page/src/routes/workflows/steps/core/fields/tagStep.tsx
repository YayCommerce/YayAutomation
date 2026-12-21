import { useState } from 'react';
import type { StepId } from '@yaymatik/types';
import * as v from 'valibot';
import { __, sprintf } from '@wordpress/i18n';

import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { defineStep } from '../defineStep';
import type { StepFormProps } from '../types';
import { useShowErrors } from './feedback';
import { TagSelect } from './TagSelect';

/** What a tag step stores: the key, and the name to make the tag with if it was deleted. */
export type TagConfig = { tag: string; name: string };

/** Mirrors PHP `TagKey::PATTERN`. */
const KEY = /^[a-z0-9][a-z0-9-]{0,99}$/;

const normalize = (config: Record<string, unknown>): TagConfig => ({
  tag: typeof config.tag === 'string' ? config.tag.trim() : '',
  name: typeof config.name === 'string' ? config.name.trim() : '',
});

const needsTag = (label: string) =>
  /* translators: %s: step name, e.g. "Add customer tag" */ sprintf(
    __('%s needs a tag.', 'yaymatik-automation-for-woocommerce'),
    label,
  );

/** Mirrors PHP `TagAction::validate()`. */
const schemaFor = (label: string) =>
  v.pipe(
    v.record(v.string(), v.unknown()),
    v.rawCheck(({ dataset, addIssue }) => {
      if (!dataset.typed) return;
      const { tag, name } = normalize(dataset.value);
      const problem =
        tag === ''
          ? needsTag(label)
          : !KEY.test(tag)
            ? __('Choose a tag.', 'yaymatik-automation-for-woocommerce')
            : [...name].length > 100
              ? __('A tag name can have up to 100 characters.', 'yaymatik-automation-for-woocommerce')
              : null;
      if (problem) {
        addIssue({
          message: problem,
          path: [{ type: 'object', origin: 'value', input: dataset.value, key: 'tag', value: tag }],
        });
      }
    }),
  ) as unknown as v.GenericSchema<TagConfig>;

function TagStepForm({ label, config, onChange }: StepFormProps<TagConfig> & { label: string }) {
  const [value, setValue] = useState(() => normalize(config));
  const showErrors = useShowErrors();
  const problem = showErrors && value.tag === '' ? needsTag(label) : null;
  return (
    <Field data-invalid={!!problem}>
      <FieldLabel htmlFor="step-tag">{__('Tag', 'yaymatik-automation-for-woocommerce')}</FieldLabel>
      <TagSelect
        id="step-tag"
        value={{ key: value.tag, name: value.name }}
        invalid={!!problem}
        onChange={(tag) => {
          const next = { tag: tag.key, name: tag.name };
          setValue(next);
          onChange(next);
        }}
      />
      {problem && <FieldError>{problem}</FieldError>}
    </Field>
  );
}

/** A step that adds or removes one tag: PHP `TagAction`. */
export const tagStep = (id: StepId) => {
  const label = window.yayMatikMeta.automation.steps[id]?.label ?? '';
  return defineStep<TagConfig>({
    id,
    kind: 'action',
    schema: schemaFor(label),
    defaults: () => ({ tag: '', name: '' }),
    normalize,
    Form: (props) => <TagStepForm {...props} label={label} />,
  });
};
