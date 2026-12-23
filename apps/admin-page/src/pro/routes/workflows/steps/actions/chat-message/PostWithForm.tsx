import { useState } from 'react';
import type * as v from 'valibot';

import { AccountSelect } from '@/routes/workflows/steps/core/fields/AccountSelect';
import { ConfigField } from '@/routes/workflows/steps/core/fields/ConfigField';
import { StepForm, type DrawnField } from '@/routes/workflows/steps/core/fields/StepForm';
import type { Config, StepFormProps } from '@/routes/workflows/steps/core/types';
import { schema, type ChatStepId } from './schema';

const URL = 'url';

/** "Post with": the app's accounts, then "A webhook URL", in one select that sets `post_with` and `account`. */
function PostWith({
  field,
  id,
  value,
  onChange,
  invalid,
  errors,
  other,
}: DrawnField & { id: string; other: DrawnField }) {
  const url = value === URL;
  return (
    <ConfigField
      label={field.label}
      htmlFor={id}
      description={url ? field.help : undefined}
      errors={url ? errors : [...errors, ...other.errors]}
    >
      <AccountSelect
        app={other.field.app ?? ''}
        id={id}
        value={url ? null : other.value}
        onChange={(account) => {
          onChange('account');
          // The same account again keeps its picks: a change clears them.
          if (account !== other.value) other.onChange(account);
        }}
        optional={false}
        invalid={invalid || (!url && other.invalid)}
        other={{
          label: field.options?.find((option) => option.value === URL)?.label ?? URL,
          chosen: url,
          onChoose: () => onChange(URL),
        }}
      />
    </ConfigField>
  );
}

/** Drawn from the catalog, with the account picked in "Post with". */
export const postWithForm = (id: ChatStepId) =>
  function PostWithForm({ config, onChange }: StepFormProps<Config>) {
    const [checks] = useState(() => schema(id) as v.GenericSchema<Config>);
    return (
      <StepForm
        fields={window.yayMatikMeta.automation.steps[id]!.fields}
        schema={checks}
        config={config}
        onChange={onChange}
        joined={{ key: 'post_with', with: 'account', Widget: PostWith }}
      />
    );
  };
