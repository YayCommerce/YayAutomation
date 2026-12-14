import { useMemo, useState } from 'react';
import * as v from 'valibot';
import { __ } from '@wordpress/i18n';

import type { StepFieldMeta } from '@/types/localize';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { CriteriaForm } from '../../conditions/criteria/Form';
import { entities, type DataField, type FieldSource } from '../../core/data';
import { ConfigField } from '../../core/fields/ConfigField';
import { useVariableScope, VariableScopeContext } from '../../core/fields/variableScope';
import type { StepFormProps } from '../../core/types';
import type { Variable } from '../../core/variables';
import { QueryPreview } from './QueryPreview';
import { schema, type GetDataConfig } from './schema';

/** The fields of an entity a query can read: the only ones its filters offer. */
function queryableFields(item: string): DataField[] {
  return entities.find((entity) => entity.id === item)?.fields.filter((field) => field.queryable) ?? [];
}

/**
 * The step's own picker scope: the entity's queryable fields only, no trigger, no steps. A filter reads fixed
 * values from the store, never a variable.
 */
function queryScope(item: string, base: ReturnType<typeof useVariableScope>) {
  const own = queryableFields(item);
  const variables: Variable[] = own
    .filter((field) => field.mergeTag !== false)
    .map((field) => ({ key: field.key, label: field.label, type: field.valueType, block: false }));
  const fields: FieldSource = {
    trigger: null,
    field: (key) => own.find((field) => field.key === key),
    label: (path) => own.find((field) => field.key === path)?.label,
    lists: [],
  };
  return { ...base, variables, fields, lists: [], trigger: null, steps: {} };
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
  const valid = v.safeParse(schema, value).success;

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
