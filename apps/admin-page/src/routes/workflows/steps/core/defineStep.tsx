import { useState, type ReactNode } from 'react';
import * as v from 'valibot';

import type { CatalogStepMeta } from '@/types/localize';
import { alwaysAvailable, checkedTrigger, type FieldSource } from './data';
import { defaultsFromFields, schemaFromFields } from './fields/catalogSchema';
import { StepForm } from './fields/StepForm';
import { stepIcons } from './icons';
import { logoIcon } from './logoIcon';
import { MARKED } from './marks';
import { renderSummary } from './summary';
import { templatePaths } from './template';
import type { Config, Step, StepFormProps, StepSpec } from './types';

export { PLACEHOLDER, plainSummary, value } from './marks';

/** A step summary with its values in bold and its placeholders in italics. */
export function SummaryText({ text }: { text: string }) {
  const parts: ReactNode[] = [];
  let last = 0;
  for (const match of text.matchAll(MARKED)) {
    parts.push(text.slice(last, match.index));
    parts.push(
      match[1] !== undefined ? (
        <em key={match.index}>{match[1]}</em>
      ) : (
        <strong key={match.index} className="font-semibold">
          {match[2]}
        </strong>
      ),
    );
    last = match.index + match[0].length;
  }
  parts.push(text.slice(last));
  return parts;
}

/**
 * A step for the registry; it needs only `id` and `kind`: its schema, defaults and form come from
 * its PHP catalog fields (`StepForm`), unless it passes its own.
 */
export function defineStep<TConfig extends Config>({
  schema: ownSchema,
  defaults: ownDefaults,
  normalize: ownNormalize,
  uses,
  contextIssue,
  summaryValues,
  Form,
  own,
  Footer,
  handles,
  outputs,
  facts,
  inactivePlugin,
  loopItem,
  ...spec
}: StepSpec<TConfig>): Step {
  const catalog: CatalogStepMeta | undefined = window.yayMatikMeta.automation.steps[spec.id];
  if (!catalog) throw new Error(`Step "${spec.id}" isn't in PHP's catalog.`);
  const requires = catalog.requires ?? [];
  const fields = catalog.fields;

  const schema = ownSchema ?? (schemaFromFields(fields, catalog.label) as v.GenericSchema<TConfig>);
  const fieldDefaults = defaultsFromFields(fields) as TConfig;
  const defaults = ownDefaults ?? (() => structuredClone(fieldDefaults));
  // Only its fields' keys, like PHP `Field::sanitize_all()`.
  const keep = (config: Config) => Object.fromEntries(Object.entries(config).filter(([key]) => key in fieldDefaults));
  const normalize = ownNormalize ?? ((config: Config) => ({ ...defaults(), ...keep(config) }) as TConfig);

  const variableFields = fields.filter((field) => field.variables).map((field) => field.key);
  // A text, or the texts of a key => text mapping (Call workflow's inputs), as PHP `Validator::tag_error()` reads them.
  const textsOf = (value: unknown) =>
    typeof value === 'string'
      ? [value]
      : value && typeof value === 'object' && !Array.isArray(value)
        ? Object.values(value).filter((text): text is string => typeof text === 'string')
        : [];
  const tags = (config: Config) =>
    Object.entries(config).flatMap(([field, value]) =>
      variableFields.includes(field)
        ? [...new Set(textsOf(value).flatMap(templatePaths))].map((path) => ({ field, path }))
        : [],
    );

  const firstIssue = (config: Config, fields?: FieldSource) => {
    const result = v.safeParse(schema, normalize(config));
    if (!result.success) {
      const [{ message, path }] = result.issues;
      const field = path?.[0]?.key;
      return typeof field === 'string' ? { message, field } : { message };
    }
    return fields && checkedTrigger(fields.trigger) && contextIssue ? contextIssue(normalize(config), fields) : null;
  };

  // Its own form, else one drawn from the fields. Nothing when there's nothing to set.
  const hasForm = !!Form || fields.length > 0 || !!Footer;

  function StepConfigForm({ config, onChange }: StepFormProps<Config>) {
    // Normalized once, so the form's default values keep a stable identity.
    const [initial] = useState(() => normalize(config));
    // The latest values, for the footer.
    const [current, setCurrent] = useState(initial);
    // An editor with `openOn` shows one setting at a time: what a new design is copied from, then the design.
    const [copying, setCopying] = useState(false);
    const { field: editorField = '', openOn } = catalog?.editor ?? {};
    const hasDesign = !['', null, undefined].includes(current[editorField] as string | null | undefined);
    const change = (next: Config) => {
      setCurrent(next as TConfig);
      onChange(next);
    };
    const form = Form ? (
      <Form config={initial} onChange={change as (config: TConfig) => void} />
    ) : (
      <StepForm
        fields={fields}
        schema={schema as v.GenericSchema<Config>}
        config={initial}
        onChange={change}
        oneOf={openOn ? { shown: hasDesign && !copying ? editorField : openOn, editorField, openOn } : undefined}
        own={own}
      />
    );
    if (!Footer) return form;
    return (
      <div className="flex flex-col gap-2">
        {form}
        <Footer config={current} copying={copying} onCopying={setCopying} />
      </div>
    );
  }

  return {
    ...spec,
    label: catalog.label,
    description: catalog.description,
    icon: catalog.icon ? stepIcons[catalog.icon] : logoIcon(catalog.plugin),
    plugin: catalog.plugin,
    provides: catalog.provides ?? [],
    requires,
    outputs: (config) => (outputs ? outputs(normalize(config)) : catalog.outputs),
    facts: (config) => (facts ? facts(normalize(config)) : null),
    handles: (config) => (handles ? handles(normalize(config)) : catalog.handles),
    container: catalog.container,
    retryable: catalog.retryable,
    retryNote: catalog.retryNote,
    ends: catalog.ends,
    category: catalog.category,
    email: catalog.email,
    due: catalog.due,
    defaults,
    normalize,
    firstIssue,
    firstError: (config, fields) => firstIssue(config, fields)?.message ?? null,
    tags: (config) => tags(normalize(config)),
    // An issue about one of these shows under it; a custom form draws its own fields.
    drawsField: (key) =>
      !Form &&
      fields.some(
        (field) =>
          field.key === key &&
          !['notice', 'rules', 'number_unit', 'paths', 'inputs', 'input_values'].includes(field.type),
      ),
    uses: (config) => {
      const items = uses ? uses(normalize(config)) : requires;
      return [...new Set(items)].filter((item) => !alwaysAvailable.includes(item));
    },
    inactivePlugin: (config) => (inactivePlugin ? inactivePlugin(normalize(config)) : null),
    loopItem: (config) => (loopItem ? loopItem(normalize(config)) : null),
    summary: (config, at) => renderSummary(catalog.summary, fields, normalize(config), summaryValues, at),
    Form: hasForm ? StepConfigForm : undefined,
  };
}
