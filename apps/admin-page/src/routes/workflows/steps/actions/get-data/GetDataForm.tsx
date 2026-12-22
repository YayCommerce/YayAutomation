import { useMemo, useState } from 'react';
import * as v from 'valibot';
import { __ } from '@wordpress/i18n';

import type { StepFieldMeta } from '@/types/localize';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { CriteriaForm } from '../../conditions/criteria/Form';
import { ConfigField } from '../../core/fields/ConfigField';
import { useVariableScope, VariableScopeContext } from '../../core/fields/variableScope';
import type { StepFormProps } from '../../core/types';
import type { Variable } from '../../core/variables';
import { QueryPreview } from './QueryPreview';
import { entityFields, queryableFields, schemaFor, type GetDataConfig } from './schema';

/**
 * The step's own picker scope: the entity's queryable fields only, no trigger, no steps. A filter reads fixed
 * values from the store, never a variable.
 */
export function queryScope(item: string, base: ReturnType<typeof useVariableScope>) {
  const own = queryableFields(item);
  const variables: Variable[] = own
    .filter((field) => field.mergeTag !== false)
    .map((field) => ({ key: field.key, label: field.label, type: field.valueType, block: false }));
  return { ...base, variables, fields: entityFields(item), lists: [], trigger: null, steps: {} };
}

/** Filters, the order, and what they find now. `item`: the entity's id (`order`); `noun`: what is found, plural. */
export function GetDataForm({
  stepId,
  item,
  noun,
  sort,
  config,
  onChange,
}: StepFormProps<GetDataConfig> & { stepId: string; item: string; noun: string; sort: StepFieldMeta }) {
  const [value, setValue] = useState(config);
  const base = useVariableScope();
  const scope = useMemo(() => queryScope(item, base), [item, base]);
  const update = (next: GetDataConfig) => {
    setValue(next);
    onChange(next);
  };
  const valid = v.safeParse(schemaFor(item), value).success;

  return (
    <VariableScopeContext.Provider value={scope}>
      <div className="flex flex-col gap-4">
        <div className="flex flex-col gap-2">
          <CriteriaForm
            filtering
            config={{ match: value.match, rules: value.rules }}
            onChange={({ match, rules }) => update({ ...value, match, rules })}
          />
          {value.rules.length === 0 && (
            <p className="text-muted-foreground text-[12.5px]">
              {__('With no filters, every one is found.', 'yaymatik-automation-for-woocommerce')}
            </p>
          )}
        </div>
        <ConfigField label={sort.label} htmlFor="step-field-sort" description={sort.help} errors={[]}>
          <Select
            value={value.sort}
            onValueChange={(next) => update({ ...value, sort: next as GetDataConfig['sort'] })}
          >
            <SelectTrigger id="step-field-sort" className="w-full">
              <SelectValue />
            </SelectTrigger>
            <SelectContent>
              {(sort.options ?? []).map((option) => (
                <SelectItem key={option.value} value={option.value}>
                  {option.label}
                </SelectItem>
              ))}
            </SelectContent>
          </Select>
        </ConfigField>
        <QueryPreview step={stepId} config={value} valid={valid} noun={noun} />
      </div>
    </VariableScopeContext.Provider>
  );
}
