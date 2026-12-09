import type { WorkflowGraph, WorkflowNodeData, WorkflowNodeKind } from '@yaymatik/types';

import { stepOf } from '../steps';

const ID = /^[A-Za-z0-9_-]{1,200}$/;
const BODY = 'body';

/**
 * Why the server would reject this graph's shape on save, one message per problem (empty = fine).
 * Same rules as PHP `GraphSchema::prepare()`: valid unique step ids, known steps of the
 * right kind (or none yet on a trigger or action), exactly one trigger, containers, and edges that form a tree.
 *
 * The editor can't produce a bad shape, so this guards hand-written graphs (templates). Run it before
 * `validateWorkflow()`, which assumes every step exists.
 */
export function structureErrors(graph: WorkflowGraph): string[] {
  const errors: string[] = [];
  const nodes = new Map<
    string,
    {
      kind: string;
      parentId?: string;
      badParent: boolean;
      handles: string[];
      kept: boolean;
      container: boolean;
      ends: boolean;
    }
  >();
  let triggers = 0;

  for (const node of graph.nodes) {
    if (!ID.test(node.id) || nodes.has(node.id)) errors.push(`Invalid or duplicate step id "${node.id}"`);
    // A trigger or action may be added before its step is chosen; a condition has just one step.
    const stepDef = node.data.block === null ? null : stepOf(node.data);
    if (stepDef === undefined) errors.push(`Step "${node.id}": unknown step "${node.data.block}"`);
    else if (stepDef === null && node.kind === 'condition')
      errors.push(`Step "${node.id}": a condition needs its step`);
    else if (stepDef && stepDef.kind !== node.kind)
      errors.push(`Step "${node.id}": step "${stepDef.id}" isn't a ${node.kind}`);
    if (node.kind === 'trigger') triggers++;
    const parentId = node.parentId;
    const badParent =
      parentId !== undefined &&
      (node.kind === 'trigger' || typeof parentId !== 'string' || parentId === node.id || !ID.test(parentId));
    if (badParent) errors.push(`Step "${node.id}": invalid container "${parentId}"`);
    nodes.set(node.id, {
      kind: node.kind,
      parentId,
      badParent,
      handles: stepDef ? stepDef.handles(node.data.config).map((handle) => handle.id) : [],
      // A step whose plugin is off keeps the paths and steps it was saved with; a step already reported above isn't
      // reported again for its paths.
      kept: !!stepDef?.inactive || stepDef === undefined || (stepDef === null && node.kind === 'condition'),
      container:
        !!stepDef?.container ||
        ((!!stepDef?.inactive || (stepDef === undefined && node.data.block !== null)) && node.kind === 'action'),
      ends: !!stepDef?.ends,
    });
  }
  if (triggers !== 1) errors.push(`Needs exactly one trigger (found ${triggers})`);
  for (const [id, node] of nodes) {
    const seen = new Set([id]);
    let at = node;
    while (at.parentId !== undefined && !node.badParent) {
      const parent = nodes.get(at.parentId);
      if (!parent?.container || seen.has(at.parentId)) {
        errors.push(`Step "${id}": invalid container "${node.parentId}"`);
        break;
      }
      seen.add(at.parentId);
      at = parent;
    }
  }

  const edgeIds = new Set<string>();
  const hasParent = new Set<string>();
  const usedSlots = new Set<string>();
  for (const edge of graph.edges) {
    const source = nodes.get(edge.source);
    const target = nodes.get(edge.target);
    const handle = edge.sourceHandle ?? null;
    const slot = `${edge.source}|${handle}`;
    const handleOk =
      source !== undefined &&
      !source.ends &&
      (handle === null
        ? source.kept || source.handles.length === 0
        : source.handles.includes(handle) || (source.kept && ID.test(handle)));
    const sitsIn = source && handle === BODY && source.container ? edge.source : source?.parentId;
    const valid =
      ID.test(edge.id) &&
      !edgeIds.has(edge.id) &&
      source !== undefined &&
      target !== undefined &&
      edge.source !== edge.target &&
      target.kind !== 'trigger' &&
      handleOk &&
      target.parentId === sitsIn &&
      !hasParent.has(edge.target) &&
      !usedSlots.has(slot);
    if (!valid) errors.push(`Invalid connection "${edge.id}" (${edge.source} → ${edge.target})`);
    edgeIds.add(edge.id);
    hasParent.add(edge.target);
    usedSlots.add(slot);
  }
  return errors;
}

/**
 * Whether the editor offers "+" under a step: a chosen trigger (its data decides what later steps can use), a chosen
 * action or a condition; not a step that ends the run, nor a condition this site can't read (its paths stay as saved).
 */
export function canAddUnder(kind: WorkflowNodeKind, data: WorkflowNodeData) {
  const stepDef = stepOf(data);
  return (kind === 'condition' || !!data.block) && !stepDef?.ends && !(stepDef?.inactive && kind === 'condition');
}
