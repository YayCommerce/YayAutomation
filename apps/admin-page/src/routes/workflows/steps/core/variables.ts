import type { StepId, WorkflowGraph, WorkflowNodeData } from '@yaymatik/types';
import { __, sprintf } from '@wordpress/i18n';

import type { DataItemMeta, StepOutputMeta } from '@/types/localize';
import {
  alwaysAvailable,
  dataItems,
  entities,
  fieldSource,
  loopIndexLabel,
  loopProvides,
  pathLabel,
  type ConfiguredFacts,
  type FieldSource,
} from './data';

/** One merge tag a step can insert. */
export interface Variable {
  /** Full path, e.g. `order.customer.first_name`, `steps.<id>.code`. */
  key: string;
  label: string;
  /** As a data field's `valueType`, e.g. `money`, `list<string>`. */
  type: string;
  /** A ready-made email block (e.g. a coupon box): inserted on its own line, in rich text only. */
  block: boolean;
}

/** A step's outputs for its settings. Passed in: the registry's steps import this file. */
type OutputsOf = (data: WorkflowNodeData) => StepOutputMeta[];
/** The item type of a container's list (`order_item`), null for other steps. */
type LoopItemOf = (data: WorkflowNodeData) => string | null;
/** A trigger's facts that its settings define, null for the others. */
type FactsOf = (data: WorkflowNodeData) => ConfiguredFacts;

/**
 * Variables one step can use, in the order "Insert variable" lists them: the trigger's facts, inside a
 * loop's body `loop.index` and the item's fields, the trigger's data items and the always-available ones,
 * each item's fields then those of its relations (`order.customer.first_name`), then the outputs it can
 * read, top to bottom (`steps.<id>.<key>`; a finished loop's body steps as "(last item)"). Without a
 * trigger only the always-available items. Mirrors PHP `Validator::variables()`; shared cases in
 * tests/fixtures/variables.json.
 */
export function availableVariables(
  graph: WorkflowGraph,
  nodeId: string,
  outputsOf: OutputsOf,
  loopItemOf: LoopItemOf,
  factsOf: FactsOf,
): Variable[] {
  const block = (id: string) => graph.nodes.find((node) => node.id === id)?.data.block ?? null;
  const trigger = graph.nodes.find((node) => node.kind === 'trigger');
  const triggerBlock = trigger?.data.block;
  const above = ancestors(graph, nodeId).reverse();

  const items = [
    ...new Set([
      ...(triggerBlock ? (window.yayMatikMeta.automation.steps[triggerBlock]?.provides ?? []) : []),
      ...alwaysAvailable,
      ...(triggerBlock ? above.flatMap((id) => providedByAction(block(id))) : []),
      ...loopProvidedAt(graph, nodeId, loopItemOf),
    ]),
  ];
  const triggerFacts = trigger ? factsOf(trigger.data) : null;
  const facts = (
    triggerFacts ?? (triggerBlock ? (window.yayMatikMeta.automation.steps[triggerBlock]?.facts ?? []) : [])
  ).map((fact) => ({
    key: fact.key,
    label: fact.label,
    type: fact.valueType,
    block: false,
  }));
  const loop = loopOf(graph, nodeId, loopItemOf);
  const loopEntity = loop && entities.find((entity) => entity.id === loop.item);
  const list = [
    ...facts,
    ...(loop
      ? [
          { key: 'loop.index', label: loopIndexLabel, type: 'number', block: false },
          ...(loopEntity ? itemVariables(loopEntity, 'loop.item', new Set([loopEntity.id])) : []),
        ]
      : []),
    ...items.flatMap((id) => {
      const item = dataItems.find((i) => i.id === id);
      return item ? itemVariables(item, id, new Set([id])) : [];
    }),
  ];

  for (const [id, lastItem] of readableInOrder(graph, nodeId)) {
    const node = graph.nodes.find((each) => each.id === id);
    const outputs = node ? outputsOf(node.data) : [];
    // A list for For each has no text to insert. Mirrors PHP `Validator::variables()`.
    for (const output of outputs.filter((each) => !each.list)) {
      list.push({
        key: `steps.${id}.${output.key}`,
        label: lastItem ? lastItemLabel(output.label) : output.label,
        type: output.type,
        block: !!output.block,
      });
    }
  }
  return list;
}

/** A list one step hands on, for For each. */
export interface ListSource {
  /** `steps.<id>.<key>`. */
  path: string;
  /** The step that gives it. */
  stepId: string;
  label: string;
}

/** The lists the steps above a step give, for a For each's source. Mirrors PHP `FieldSource::lists()`. */
export function availableLists(graph: WorkflowGraph, nodeId: string, outputsOf: OutputsOf): ListSource[] {
  const found: ListSource[] = [];
  for (const [id, lastItem] of readableInOrder(graph, nodeId)) {
    const node = graph.nodes.find((each) => each.id === id);
    // A list inside a finished loop is the last pass's: not one to go through.
    if (lastItem || !node) continue;
    for (const output of outputsOf(node.data).filter((each) => each.list)) {
      found.push({ path: `steps.${id}.${output.key}`, stepId: id, label: output.label });
    }
  }
  return found;
}

/** A body step's output read after its loop: "Line total (last item)". */
const lastItemLabel = (label: string) =>
  /* translators: %s: a step output's name, e.g. "Coupon code" */
  sprintf(__('%s (last item)', 'yaymatik-automation-for-woocommerce'), label);

/** What a rule may compare at a step. Mirrors PHP `Validator::fields()`. */
export function fieldsAt(
  graph: WorkflowGraph,
  nodeId: string,
  outputsOf: OutputsOf,
  loopItemOf: LoopItemOf,
  factsOf: FactsOf,
): FieldSource {
  const outputs: Record<string, StepOutputMeta> = {};
  for (const [id, lastItem] of readableInOrder(graph, nodeId)) {
    const node = graph.nodes.find((each) => each.id === id);
    for (const output of node ? outputsOf(node.data) : []) {
      outputs[`steps.${id}.${output.key}`] = {
        ...output,
        label: lastItem ? lastItemLabel(output.label) : output.label,
      };
    }
  }
  const trigger = graph.nodes.find((node) => node.kind === 'trigger');
  return fieldSource(
    trigger?.data.block ?? null,
    loopOf(graph, nodeId, loopItemOf),
    outputs,
    trigger ? factsOf(trigger.data) : null,
  );
}

/** The data items the loops a step is in give it (`order` in a For each over orders), by the item types of its containers. Mirrors PHP `Validator::context()`. */
export function loopProvidedAt(graph: WorkflowGraph, nodeId: string, loopItemOf: LoopItemOf): string[] {
  const provided: string[] = [];
  const seen = new Set<string>();
  for (
    let id = graph.nodes.find((node) => node.id === nodeId)?.parentId;
    id && !seen.has(id);
    id = graph.nodes.find((node) => node.id === id)?.parentId
  ) {
    seen.add(id);
    const container = graph.nodes.find((node) => node.id === id);
    if (container) provided.push(...loopProvides(loopItemOf(container.data)));
  }
  return [...new Set(provided)];
}

/** The loop a step is in (its container's item type), or null outside a body. */
function loopOf(graph: WorkflowGraph, nodeId: string, loopItemOf: LoopItemOf) {
  const parentId = graph.nodes.find((node) => node.id === nodeId)?.parentId;
  const parent = parentId ? graph.nodes.find((node) => node.id === parentId) : undefined;
  return parent ? { item: loopItemOf(parent.data) } : null;
}

/** Ids of the steps whose outputs a step reads, from the trigger down => true for a finished loop's body step. Mirrors PHP. */
export function readableInOrder(graph: WorkflowGraph, nodeId: string): Map<string, boolean> {
  const parentOf = new Map(graph.nodes.map((node) => [node.id, node.parentId]));
  // The containers whose body each step is in.
  const enclosing = new Map(
    graph.nodes.map((node) => {
      const found: string[] = [];
      for (let id = parentOf.get(node.id); id && !found.includes(id); id = parentOf.get(id)) found.push(id);
      return [node.id, found] as const;
    }),
  );
  const readable = new Map<string, boolean>();
  for (const id of ancestors(graph, nodeId).reverse()) {
    // A loop the step is in has no outputs yet.
    if (enclosing.get(nodeId)?.includes(id)) continue;
    readable.set(id, false);
    for (const [bodyId, containers] of enclosing) {
      if (containers.includes(id)) readable.set(bodyId, true);
    }
  }
  return readable;
}

/** Fields a rule can compare but a merge tag can't read (custom fields), of the items in `variables`. */
export const ruleOnlyVariables = (variables: Variable[]): Variable[] =>
  dataItems.flatMap((item) =>
    variables.some((variable) => variable.key.startsWith(`${item.id}.`))
      ? item.fields
          .filter((field) => field.mergeTag === false)
          .map((field) => ({ key: field.key, label: field.label, type: field.valueType, block: false }))
      : [],
  );

/** Data items an action adds for the steps below it. */
const providedByAction = (stepId: StepId | null) =>
  stepId && window.yayMatikMeta.automation.steps[stepId]?.kind === 'action'
    ? (window.yayMatikMeta.automation.steps[stepId].provides ?? [])
    : [];

/** An item's fields under a path prefix, then its relations' (a relation back to an item on the path isn't followed). */
function itemVariables(item: DataItemMeta, prefix: string, seen: Set<string>): Variable[] {
  const own = item.fields
    .filter((field) => field.mergeTag !== false)
    .map((field) => ({
      key: `${prefix}.${field.key.slice(item.id.length + 1)}`,
      label: field.label,
      type: field.valueType,
      block: !!field.block,
    }));
  const related = item.relations.flatMap((relation) => {
    const target = entities.find((i) => i.id === relation.item);
    if (!target || seen.has(target.id)) return [];
    const key = `${prefix}.${relation.key.slice(item.id.length + 1)}`;
    return itemVariables(target, key, new Set([...seen, target.id]));
  });
  return [...own, ...related];
}

/** Ids of the steps above a step, nearest first, up to the trigger. One parent per step, as PHP reads edges. */
export function ancestors(graph: WorkflowGraph, nodeId: string): string[] {
  const parents = new Map(graph.edges.map((edge) => [edge.target, edge.source]));
  const above: string[] = [];
  let id = nodeId;
  while (parents.has(id) && !above.includes(parents.get(id)!)) {
    id = parents.get(id)!;
    above.push(id);
  }
  return above;
}

/**
 * One row of the first "Insert variable" level: the loop's item, a data item, a step above and its outputs, or the
 * email blocks of the steps above (`blocks`, built by the picker).
 */
export interface VariableGroup {
  /** Data item id (`order`), `loop`, or for `source: 'step'` the step's node id. */
  id: string;
  source: 'loop' | 'data' | 'step' | 'blocks';
  /** The item's own fields (`label` null), then one section per relation path (`order.customer` → "Customer"). */
  sections: { path: string; label: string | null; variables: Variable[] }[];
}

/** `availableVariables()` grouped for "Insert variable", in the same order. */
export function groupVariables(variables: Variable[]): VariableGroup[] {
  const groups = new Map<string, VariableGroup>();
  for (const variable of variables) {
    const segments = variable.key.split('.');
    const step = segments[0] === 'steps';
    const loop = segments[0] === 'loop';
    const groupKey = step ? segments.slice(0, 2).join('.') : segments[0];
    let group = groups.get(groupKey);
    if (!group) {
      group = { id: step ? segments[1] : segments[0], source: step ? 'step' : loop ? 'loop' : 'data', sections: [] };
      groups.set(groupKey, group);
    }
    // The item's number and its own fields read as one list.
    const path = loop && segments.length <= 3 ? 'loop' : segments.slice(0, -1).join('.');
    let section = group.sections.find((s) => s.path === path);
    if (!section) {
      section = { path, label: path === groupKey ? null : relationLabel(path), variables: [] };
      group.sections.push(section);
    }
    section.variables.push(variable);
  }
  return [...groups.values()];
}

/** `order.customer` → "Customer"; deeper paths join each relation's name with " › ". */
const relationLabel = (path: string) =>
  path
    .split('.')
    .slice(1)
    .map((segment, i, rest) => {
      const prefix = [path.split('.')[0], ...rest.slice(0, i + 1)].join('.');
      return pathLabel(prefix) ?? segment;
    })
    .join(' › ');
