import { useContext, type ComponentType } from 'react';
import { useForm, useStore, type AnyFieldApi } from '@tanstack/react-form';
import type * as v from 'valibot';
import { __ } from '@wordpress/i18n';

import type { StepFieldMeta } from '@/types/localize';
import { FieldGroup } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import type { Config, StepFormProps } from '../types';
import { AccountSelect } from './AccountSelect';
import { visibleFields } from './catalogSchema';
import { ConfigField } from './ConfigField';
import { FieldIssueContext, useMarkInvalid, useShowErrors } from './feedback';
import { MultiSelect } from './MultiSelect';
import { RemoteSelect } from './RemoteSelect';
import { RichTextEditor } from './RichTextEditor';
import { useValidateOnMount } from './useValidateOnMount';
import { Notice, SecretField, TextField, ToggleField } from './widgets';

/** What one widget gets from the form. */
interface WidgetProps {
  field: StepFieldMeta;
  id: string;
  value: unknown;
  onChange: (value: unknown) => void;
  onBlur: () => void;
  invalid: boolean;
  /** For a `remote` select: the step's account field's app and its value. */
  source: { app: string; account: number | null };
}

/** One field as a widget draws it: value, setter and its errors. */
export interface DrawnField {
  field: StepFieldMeta;
  value: unknown;
  onChange: (value: unknown) => void;
  invalid: boolean;
  errors: ({ message?: string } | undefined)[];
}

/** A step's own widget for the field `key` that also sets the field `with`, which isn't drawn on its own. */
export interface JoinedWidget {
  key: string;
  with: string;
  Widget: ComponentType<DrawnField & { id: string; other: DrawnField }>;
}

/** A step's own widget for one field that `StepForm` can't draw, e.g. a list of tags stored as `inputs`. */
export type OwnWidget = ComponentType<DrawnField & { id: string }>;

/**
 * The form of a step without a custom one, drawn from its catalog `fields` in order. Checks come
 * from `schema` (built from the same fields); a field hidden by `showIf` isn't drawn. `number_unit`
 * and `rules` aren't drawn here: a step using them brings its own form. `oneOf`: an editor's two
 * settings, only `shown` is drawn.
 */
export function StepForm({
  fields,
  schema,
  config,
  onChange,
  oneOf,
  joined,
  own = {},
}: StepFormProps<Config> & {
  fields: StepFieldMeta[];
  schema: v.GenericSchema<Config>;
  oneOf?: { shown: string; editorField: string; openOn: string };
  joined?: JoinedWidget;
  own?: Record<string, OwnWidget>;
}) {
  const form = useForm({
    defaultValues: config,
    validators: { onChange: schema },
    listeners: { onChange: ({ formApi }) => onChange(formApi.state.values) },
  });
  useValidateOnMount(form);
  const markInvalid = useMarkInvalid();
  const showErrors = useShowErrors();
  // A rule only the server checks (e.g. a percentage over 100), after the last save.
  const fieldIssue = useContext(FieldIssueContext);
  const values = useStore(form.store, (state) => state.values);
  const source = {
    app: fields.find((field) => field.type === 'account')?.app ?? '',
    account: typeof values.account === 'number' ? values.account : null,
  };
  const listenersFor = (field: StepFieldMeta) =>
    // Another account's service has other items, so its remote picks start blank.
    field.type === 'account'
      ? {
          onChange: () =>
            fields.filter((other) => other.remote).forEach((other) => form.setFieldValue(other.key, null)),
        }
      : undefined;
  const drawn = (field: StepFieldMeta, api: AnyFieldApi): DrawnField => ({
    field,
    value: api.state.value,
    onChange: api.handleChange,
    invalid: markInvalid(api.state.meta) || (showErrors && fieldIssue?.field === field.key),
    errors: [...api.state.meta.errors, fieldIssue?.field === field.key ? fieldIssue : undefined],
  });
  const joinedWith = fields.find((field) => field.key === joined?.with);
  const isDrawn = ({ key }: StepFieldMeta) =>
    !oneOf || key === oneOf.shown || (key !== oneOf.editorField && key !== oneOf.openOn);

  return (
    <FieldGroup>
      {visibleFields(fields, values).map((field) => {
        if (field.type === 'notice') return <Notice key={field.key} label={field.label} text={field.text ?? ''} />;
        if (!isDrawn(field) || field.key === joined?.with) return null;
        if (joined && joinedWith && field.key === joined.key) {
          return (
            <form.Field key={field.key} name={field.key}>
              {(api) => (
                <form.Field name={joinedWith.key} listeners={listenersFor(joinedWith)}>
                  {(other) => (
                    <joined.Widget
                      id={`step-field-${field.key}`}
                      {...drawn(field, api)}
                      other={drawn(joinedWith, other)}
                    />
                  )}
                </form.Field>
              )}
            </form.Field>
          );
        }
        const Own = own[field.key];
        if (Own) {
          return (
            <form.Field key={field.key} name={field.key}>
              {(api) => <Own id={`step-field-${field.key}`} {...drawn(field, api)} />}
            </form.Field>
          );
        }
        return (
          <form.Field key={field.key} name={field.key} listeners={listenersFor(field)}>
            {(api) => {
              const { invalid, errors } = drawn(field, api);
              return (
                <Widget
                  field={field}
                  id={`step-field-${field.key}`}
                  value={api.state.value}
                  onChange={(value) => {
                    // Another design chosen by hand: what the last one was copied from says nothing about it. First, as
                    // only a drawn field's change is reported.
                    if (field.key === oneOf?.editorField) form.setFieldValue(oneOf.openOn, '');
                    api.handleChange(value);
                  }}
                  onBlur={api.handleBlur}
                  invalid={invalid}
                  source={source}
                  errors={errors}
                />
              );
            }}
          </form.Field>
        );
      })}
    </FieldGroup>
  );
}

function Widget({ errors, ...props }: WidgetProps & { errors: ({ message?: string } | undefined)[] }) {
  const { field, id, value, onChange, onBlur, invalid } = props;
  const labelled = (control: React.ReactNode) => (
    <ConfigField label={field.label} htmlFor={id} description={field.help} errors={errors}>
      {control}
    </ConfigField>
  );
  if (field.type === 'text' && field.secret) {
    return (
      <SecretField
        id={id}
        label={field.label}
        help={field.help}
        placeholder={field.placeholder}
        value={String(value ?? '')}
        onChange={onChange}
        onBlur={onBlur}
        invalid={invalid}
        errors={errors}
      />
    );
  }
  switch (field.type) {
    case 'toggle':
      return <ToggleField id={id} label={field.label} help={field.help} checked={value === true} onChange={onChange} />;
    case 'html':
      return (
        <RichTextEditor
          id={id}
          label={field.label}
          help={field.help}
          variables={!!field.variables}
          value={String(value ?? '')}
          onChange={onChange}
          onBlur={onBlur}
          invalid={invalid}
          errors={errors}
        />
      );
    case 'text':
    case 'emails':
    case 'textarea':
      return (
        <TextField
          id={id}
          label={field.label}
          help={field.help}
          placeholder={field.placeholder}
          multiline={field.type === 'textarea'}
          variables={!!field.variables}
          suggest={field.suggest}
          value={String(value ?? '')}
          onChange={onChange}
          onBlur={onBlur}
          invalid={invalid}
          errors={errors}
        />
      );
    case 'select':
      if (field.remote) {
        return (
          <RemoteSelect
            key={props.source.account}
            field={field}
            id={id}
            app={props.source.app}
            account={props.source.account}
            value={value}
            onChange={onChange}
            invalid={invalid}
            errors={errors}
          />
        );
      }
      return labelled(<SelectWidget {...props} />);
    case 'multiselect':
      return labelled(
        <MultiSelect
          id={id}
          options={field.options ?? []}
          value={Array.isArray(value) ? (value as string[]) : []}
          onChange={onChange}
          placeholder={field.placeholder ?? ''}
          invalid={invalid}
        />,
      );
    case 'number':
      return labelled(<NumberInput {...props} />);
    case 'account':
      return labelled(
        <AccountSelect
          app={field.app ?? ''}
          id={id}
          value={value}
          onChange={onChange}
          optional={!field.required}
          invalid={invalid}
        />,
      );
    default:
      return null;
  }
}

function SelectWidget({ field, id, value, onChange, invalid }: WidgetProps) {
  return (
    <Select value={String(value ?? '')} onValueChange={onChange}>
      <SelectTrigger id={id} className="w-full" aria-invalid={invalid}>
        <SelectValue placeholder={field.placeholder ?? __('Choose an option', 'yaymatik-automation-for-woocommerce')} />
      </SelectTrigger>
      <SelectContent>
        {(field.options ?? []).map((option) => (
          <SelectItem key={option.value} value={option.value}>
            {option.label}
          </SelectItem>
        ))}
      </SelectContent>
    </Select>
  );
}

/** Blank is null, like PHP's `number` field. */
function NumberInput({ field, id, value, onChange, onBlur, invalid }: WidgetProps) {
  return (
    <Input
      id={id}
      type="number"
      inputMode="decimal"
      min={field.min}
      max={field.max}
      value={typeof value === 'number' ? value : ''}
      placeholder={field.placeholder}
      onChange={(event) => onChange(event.target.value === '' ? null : event.target.valueAsNumber)}
      onBlur={onBlur}
      aria-invalid={invalid}
    />
  );
}
