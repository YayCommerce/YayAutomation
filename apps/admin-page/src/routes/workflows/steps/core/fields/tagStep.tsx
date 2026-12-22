import { useState } from 'react';
import type { StepId } from '@yaymatik/types';
import * as v from 'valibot';
import { __, sprintf } from '@wordpress/i18n';

import { Button } from '@/components/ui/button';
import { Field, FieldDescription, FieldError, FieldLabel } from '@/components/ui/field';
import { defineStep } from '../defineStep';
import { value } from '../marks';
import type { StepFormProps } from '../types';
import { useShowErrors } from './feedback';
import { TagSelect } from './TagSelect';

/**
 * What a tag step stores: the key, and the name to make the tag with if it was deleted. `pick` is the trigger's "Only this tag."
 * with the tag cleared: it fails the check, so it is never saved.
 */
export type TagConfig = { tag: string; name: string; pick?: true };

/** Mirrors PHP `TagKey::PATTERN`. */
const KEY = /^[a-z0-9][a-z0-9-]{0,99}$/;

const normalize = (config: Record<string, unknown>): TagConfig => ({
  tag: typeof config.tag === 'string' ? config.tag.trim() : '',
  name: typeof config.name === 'string' ? config.name.trim() : '',
  ...(config.pick === true ? { pick: true as const } : {}),
});

const needsTag = (label: string) =>
  /* translators: %s: step name, e.g. "Add customer tag" */ sprintf(
    __('%s needs a tag.', 'yaymatik-automation-for-woocommerce'),
    label,
  );

const chooseTag = () => __('Choose a tag.', 'yaymatik-automation-for-woocommerce');

/** Mirrors PHP `TagAction::validate()`, and `CustomerTagAdded::validate()` when the tag is optional. */
const schemaFor = (label: string, optional: boolean) =>
  v.pipe(
    v.record(v.string(), v.unknown()),
    v.rawCheck(({ dataset, addIssue }) => {
      if (!dataset.typed) return;
      const { tag, name, pick } = normalize(dataset.value);
      const problem =
        tag === ''
          ? optional
            ? pick
              ? chooseTag()
              : null
            : needsTag(label)
          : !KEY.test(tag)
            ? chooseTag()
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

function TagStepForm({
  label,
  optional,
  config,
  onChange,
}: StepFormProps<TagConfig> & { label: string; optional: boolean }) {
  const [value, setValue] = useState(() => normalize(config));
  // A tag taken out of the field says what's missing at once, not only after Update.
  const [cleared, setCleared] = useState(false);
  const showErrors = useShowErrors() || cleared;
  const only = value.tag !== '' || !!value.pick;
  const problem =
    !showErrors || value.tag !== '' ? null : !optional ? needsTag(label) : value.pick ? chooseTag() : null;
  const update = (next: TagConfig) => {
    setValue(next);
    onChange(next);
  };
  return (
    <Field data-invalid={!!problem}>
      <FieldLabel htmlFor="step-tag">{__('Tag', 'yaymatik-automation-for-woocommerce')}</FieldLabel>
      <TagSelect
        id="step-tag"
        value={{ key: value.tag, name: value.name }}
        invalid={!!problem}
        onChange={(tag) => {
          if (tag.key === '') setCleared(true);
          update(
            tag.key === '' && optional && only ? { tag: '', name: '', pick: true } : { tag: tag.key, name: tag.name },
          );
        }}
      />
      {optional && (
        <FieldDescription className="flex items-center gap-2">
          {only
            ? __('Only this tag.', 'yaymatik-automation-for-woocommerce')
            : __('Any tag.', 'yaymatik-automation-for-woocommerce')}
          {only && (
            <Button variant="link" size="sm" className="h-auto p-0" onClick={() => update({ tag: '', name: '' })}>
              {__('Any tag', 'yaymatik-automation-for-woocommerce')}
            </Button>
          )}
        </FieldDescription>
      )}
      {problem && <FieldError>{problem}</FieldError>}
    </Field>
  );
}

/** A step set to one tag: an action that adds or removes it (PHP `TagAction`), or the trigger, where no tag means any. */
export const tagStep = (id: StepId, kind: 'action' | 'trigger' = 'action') => {
  const label = window.yayMatikMeta.automation.steps[id]?.label ?? '';
  const optional = kind === 'trigger';
  return defineStep<TagConfig>({
    id,
    kind,
    schema: schemaFor(label, optional),
    defaults: () => ({ tag: '', name: '' }),
    normalize,
    Form: (props) => <TagStepForm {...props} label={label} optional={optional} />,
    // The summary reads the stored name; a trigger without a tag runs on any tag, which is set, not missing.
    ...(optional
      ? {
          summaryValues: {
            name: (config) =>
              value(config.tag === '' ? __('Any tag', 'yaymatik-automation-for-woocommerce') : config.name),
          },
        }
      : {}),
  });
};
