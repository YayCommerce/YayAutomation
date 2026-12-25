import { __, sprintf } from '@wordpress/i18n';

import type { DataFieldType, DataItemMeta, StepOutputMeta } from '@/types/localize';
import { messages } from '../../model/messages';
import { templateErrors, templatePaths } from './template';

/** Data items and their fields, from PHP `DataRegistry`. */

export type DataField = DataItemMeta['fields'][number];

const meta = window.yayMatikMeta.automation;

export const dataItems = meta.data;

/** Items every workflow has, whatever the trigger supplies. */
export const alwaysAvailable = meta.always;

const fields = new Map(dataItems.flatMap((item) => item.fields).map((field) => [field.key, field] as const));

/** Each trigger's facts by key, as in PHP `DataRegistry::field()`; an off plugin's keep their keys only, read as text. */
const facts = new Map<string, Map<string, DataField>>([
  ...Object.entries(meta.inactiveSteps).map(([id, step]) => [
    id,
    new Map(
      step.facts.map((key) => [
        `trigger.${key}`,
        { key: `trigger.${key}`, label: key, type: 'string' as const, valueType: 'string', conditional: false },
      ]),
    ),
  ]),
  ...Object.entries(meta.steps).map(([id, step]) => [id, new Map((step?.facts ?? []).map((f) => [f.key, f]))]),
] as [string, Map<string, DataField>][]);

/** The module whose id starts a data key's item or field; the longest one wins, '' when none does. */
function ownerOf(key: string, modules: string[]): string {
  const [item = '', field = ''] = key.split('.');
  return modules
    .filter((module) => item.startsWith(`${module}_`) || field.startsWith(`${module}_`))
    .reduce((longest, module) => (module.length > longest.length ? module : longest), '');
}

const activeModules = meta.plugins.map((plugin) => plugin.id);

/** The plugin, off now, that declared a data key's item or field. Mirrors PHP `StepIndex::inactive_plugin()`. */
export function inactivePlugin(key: string): string | null {
  if (fields.has(key)) return null;
  // Active modules included: an off module's id may start an active one's.
  return meta.inactivePlugins[ownerOf(key, [...Object.keys(meta.inactivePlugins), ...activeModules])] ?? null;
}

/** The id of the plugin that added the field a rule or merge-tag path reads; undefined for core's and unknown ones. */
export function pluginOfPath(path: string): string | undefined {
  // A rule may read a field merge tags can't.
  const key = (fieldByKey(path) ?? fieldByPath(path))?.key;
  return key ? ownerOf(key, activeModules) || undefined : undefined;
}

/** A trigger's facts that depend on its settings (Called by workflow's inputs); null = the ones its catalog entry lists. */
export type ConfiguredFacts = DataField[] | null;

/** A data field, or a fact of the workflow's trigger (its step id, and its settings' facts when it has them). */
export const fieldByKey = (
  key: string,
  trigger?: string | null,
  configured: ConfiguredFacts = null,
): DataField | undefined => {
  if (!key.startsWith('trigger.')) return fields.get(key);
  if (configured) return configured.find((fact) => fact.key === key);
  return trigger ? facts.get(trigger)?.get(key) : undefined;
};

/** Every entity a step can read: the data items, then those read only through a list (`order_item`). */
export const entities = [...dataItems, ...meta.entities];

/** A list's item type: `list<entity<order_item>>` → `order_item`. Mirrors PHP `Type::item_type()`. */
export const listItemType = (valueType: string) => /^list<entity<([a-z0-9_]+)>>$/.exec(valueType)?.[1] ?? null;

/** What a rule may compare at one step. Mirrors PHP `FieldSource`. */
export interface FieldSource {
  /** The workflow's trigger (its step id); null until one is chosen. */
  trigger: string | null;
  field: (key: string) => DataField | undefined;
  /** A merge tag's name at the step, e.g. "Item number"; undefined when nothing there defines it. */
  label: (path: string) => string | undefined;
  /** `steps.<id>.<key>` of the lists Get data steps above give, for a For each. */
  lists: string[];
}

/** Condition types of the step outputs a rule can compare. Mirrors PHP `FieldSource::from_output()`. */
const outputConditionTypes: Record<string, DataFieldType> = {
  string: 'string',
  number: 'number',
  money: 'number',
  enum: 'enum',
  boolean: 'boolean',
};

/** The fields at a step: data items, facts, inside a loop's body `loop.*`, and the outputs it can read. */
export function fieldSource(
  trigger: string | null,
  loop: { item: string | null } | null = null,
  outputs: Record<string, StepOutputMeta> = {},
  configured: ConfiguredFacts = null,
): FieldSource {
  const field = (key: string): DataField | undefined => {
    const segments = key.split('.');
    if (segments[0] === 'steps') {
      const output = outputs[key];
      const type = output && outputConditionTypes[output.type];
      return type
        ? { key, label: output.label, type, valueType: output.type, conditional: true, options: output.options }
        : undefined;
    }
    if (segments[0] !== 'loop') return fieldByKey(key, trigger, configured);
    if (!loop) return undefined;
    if (key === 'loop.index') {
      return { key, label: loopIndexLabel, type: 'number', valueType: 'number', conditional: true };
    }
    if (segments[1] !== 'item' || segments.length < 3) return undefined;
    // Relations are followed like merge tags: `loop.item.product.name`.
    let entity = entities.find((each) => each.id === loop.item);
    for (const [i, segment] of segments.slice(2).entries()) {
      if (!entity) return undefined;
      const own = `${entity.id}.${segment}`;
      if (i === segments.length - 3) {
        const found = entity.fields.find((each) => each.key === own);
        return found && { ...found, key };
      }
      const relation = entity.relations.find((each) => each.key === own);
      entity = relation && entities.find((each) => each.id === relation.item);
    }
    return undefined;
  };
  const label = (path: string) => {
    const first = path.split('.')[0];
    if (first === 'steps') return outputs[path]?.label;
    return first === 'loop' ? field(path)?.label : pathLabel(path, trigger, configured);
  };
  return {
    trigger,
    field,
    label,
    lists: Object.entries(outputs)
      .filter(([, output]) => output.list)
      .map(([path]) => path),
  };
}

/** The data items an item of a For each list gives its body: its own when it is one, and its relations'. Mirrors PHP `DataRegistry::loop_provides()`. */
export const loopProvides = (type: string | null): string[] =>
  entities.find((entity) => entity.id === type)?.provides ?? [];

/** "Order data isn’t available at this step", and where it could come from. Mirrors PHP `Messages::missing_data()`. */
export function missingDataText(id: string): string {
  const sources = dataItems.find((item) => item.id === id)?.sources ?? [];
  return sources.length
    ? sprintf(messages.missingDataIn, itemLabel(id), sources.join(', '))
    : sprintf(messages.missingData, itemLabel(id));
}

/** "Inside this loop, Order and Customer mean each item’s." for a For each over this item type; null when it gives none. */
export function loopNote(type: string | null): string | null {
  const labels = loopProvides(type).map(itemLabel);
  if (!labels.length) return null;
  return labels.length === 1
    ? /* translators: %s: a data item, e.g. "Customer" */ sprintf(
        __('Inside this loop, %s means each item’s.', 'yaymatik-automation-for-woocommerce'),
        labels[0],
      )
    : /* translators: %s: data items, e.g. "Order and Customer" */ sprintf(
        __('Inside this loop, %s mean each item’s.', 'yaymatik-automation-for-woocommerce'),
        labels.join(' and '),
      );
}

/** `loop.index`'s name. */
export const loopIndexLabel = __('Item number', 'yaymatik-automation-for-woocommerce');

/** `trigger.<key>`: a fact, which only the workflow's trigger can define. */
export const isFactPath = (path: string) => {
  const [first, key, ...rest] = path.split('.');
  // A fact learned from a nested body is keyed with dots (`trigger.reward.code`); a data item's path never is a fact.
  return first === 'trigger' && !!key && (!rest.length || !dataItems.some((item) => item.id === key));
};

/** The trigger to check fact rules against: none while its plugin is off, as PHP skips `context_error()` then. */
export const checkedTrigger = (trigger: string | null | undefined) =>
  trigger && meta.inactiveSteps[trigger] ? undefined : trigger;

/** `order.total` → `order`. */
export const itemOf = (key: string) => key.split('.')[0];

export const itemLabel = (id: string) =>
  entities.find((item) => item.id === id)?.label ??
  (id === 'trigger' ? __('Trigger', 'yaymatik-automation-for-woocommerce') : id);

/** Operator ids for a field type, from PHP `Operators::BY_TYPE`. */
export const operatorsFor = (type: DataFieldType) => meta.operators[type];

/** Operators that compare against nothing. Mirrors PHP `Operators::needs_value()`. */
export const needsValue = (operator: string) =>
  !['is_empty', 'is_not_empty', 'is_true', 'is_false', 'is_set', 'is_not_set'].includes(operator);

/** Operators whose value is a list. Mirrors PHP `Operators::takes_list()`. */
export const takesList = (operator: string) =>
  ['matches_any', 'matches_all', 'matches_none', 'is_any_of'].includes(operator);

/** Operators whose value is an amount and a unit. Mirrors PHP `Operators::is_relative()`. */
export const isRelative = (operator: string) => ['in_last', 'not_in_last'].includes(operator);

/** How each operator reads in the condition's rules and summary ("is greater than"), from PHP `Operators::labels()`. */
export const operatorLabels = meta.operatorLabels;

/** Merge tag for a key, as inserted by "Insert variable". */
export const variableTag = (key: string) => `{{ ${key} }}`;

/** A path without the optional `trigger.` prefix, split: `trigger.order.total` → `['order', 'total']`. */
export const pathSegments = (path: string) => {
  const segments = path.split('.');
  return segments[0] === 'trigger' ? segments.slice(1) : segments;
};

/** A step output's path: `steps.<step id>.<key>`. Which steps exist is up to the graph. */
export const isStepPath = (segments: string[]) => segments[0] === 'steps';

/**
 * What a merge-tag path reads, following relations: a data field (`order.customer.first_name` →
 * `customer.first_name`), a relation itself (`order.customer`), or undefined. Mirrors PHP
 * `Validator::has_field()`.
 */
function resolvePath(path: string, trigger?: string | null, configured: ConfiguredFacts = null) {
  const fact = path.startsWith('trigger.') ? fieldByKey(path, trigger, configured) : undefined;
  if (fact) return { field: fact };
  const [first, ...rest] = pathSegments(path);
  let item = dataItems.find((i) => i.id === first);
  for (const [i, segment] of rest.entries()) {
    if (!item) return undefined;
    const key = `${item.id}.${segment}`;
    const relation = item.relations.find((r) => r.key === key);
    if (i === rest.length - 1) {
      const field = fieldByKey(key);
      if (field) return field.mergeTag === false ? undefined : { field };
      return relation && { relation };
    }
    item = relation && dataItems.find((target) => target.id === relation.item);
  }
  return undefined;
}

/** The data field a merge-tag path reads, following relations (`order.customer.first_name` → `customer.first_name`). */
export const fieldByPath = (path: string): DataField | undefined => resolvePath(path)?.field;

/** The name of what a merge-tag path reads ("Customer first name"), or undefined for a path nothing defines. */
export const pathLabel = (
  path: string,
  trigger?: string | null,
  configured: ConfiguredFacts = null,
): string | undefined => {
  const found = resolvePath(path, trigger, configured);
  return found?.field?.label ?? found?.relation?.label;
};

/**
 * The first problem with the merge tags in these texts, or null: a malformed tag or unknown filter,
 * then a path nothing defines. Per text, like PHP `Validator::tag_error()`; whether the step can reach
 * the data, and any `trigger.` path, is the workflow's check (`reachProblem()`).
 */
export function tagError(texts: string[]) {
  for (const text of texts) {
    const error = templateErrors(text)[0];
    if (error) return error;
    const unknown = templatePaths(text).find((path) => {
      const segments = pathSegments(path);
      if (isStepPath(segments)) return segments.length !== 3;
      // What the loop's item has depends on the For each it is in: the workflow's check.
      if (segments[0] === 'loop') return false;
      // The trigger's facts, learned ones too (`trigger.customer.phone_alt`), are the workflow's check.
      if (path.startsWith('trigger.')) return false;
      return !resolvePath(path);
    });
    if (unknown) return sprintf(messages.unknownVariable, variableTag(unknown));
  }
  return null;
}
