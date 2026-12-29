import type {
  DueSetting,
  StepHandle,
  StepId,
  WorkflowGraph,
  WorkflowNode,
  WorkflowNodeData,
  WorkflowNodeKind,
} from '@yaymatik/types';
import { __, sprintf } from '@wordpress/i18n';

import { newNodeData, stepOf, withStep } from '../steps';
import { createId } from './ids';

/**
 * Pure graph updates: (graph, …args) → new graph. The form calls these through
 * `setFieldValue('graph', (graph) => …)`, so each edit is one atomic value change.
 */

/** Layout grid for new nodes. Template graphs use the same grid so added steps line up. */
// Top-to-top: a card is 86px tall, leaving room for a clear edge and the "+" below it.
// Branches sit far enough apart that two 290px cards side by side keep a gap.
export const ROW_GAP = 170;
export const BRANCH_OFFSET = 200;
/** A card's least width. Positions are cards' top-left corners. */
export const CARD_WIDTH = 290;
/** Room for one path's label under a card with many paths. */
const PATH_WIDTH = 88;
/** A container's paths: its body, then past it. */
const BODY = 'body';
const DONE = 'done';

/** A card's width: wider when its paths' labels need the room. */
export const nodeWidth = (pathCount: number) => Math.max(CARD_WIDTH, pathCount * PATH_WIDTH);

const widthOf = (graph: Pick<WorkflowGraph, 'edges'>, node: Pick<WorkflowNode, 'id' | 'kind' | 'data'>) =>
  nodeWidth(handlesOf(graph, node).length);

/** Where a child on path `index` of `count` sits, centre to the parent's centre: 2 × BRANCH_OFFSET apart and centred. */
const branchOffset = (index: number, count: number) =>
  index < 0 || count < 2 ? 0 : (2 * index - (count - 1)) * BRANCH_OFFSET;

/** The step's paths out, in order (a condition's Yes, then No); none = one unnamed path. */
export function handlesOf(graph: Pick<WorkflowGraph, 'edges'>, node: Pick<WorkflowNode, 'id' | 'kind' | 'data'>) {
  const stepDef = stepOf(node.data);
  // Only a condition's own code names its paths; one this site can't read keeps its saved ones, numbered.
  if (!stepDef?.inactive || node.kind !== 'condition') return stepDef?.handles(node.data.config) ?? [];
  const saved = graph.edges.flatMap((edge) =>
    edge.source === node.id && edge.sourceHandle !== undefined ? [edge.sourceHandle] : [],
  );
  return [...new Set(saved)].map((id, index) => ({
    id,
    /* translators: %d: path number, starting at 1 */
    label: sprintf(__('Path %d', 'yaymatik-automation-for-woocommerce'), index + 1),
  }));
}

/** True when the node's source handle (none for a step without handles) already has an outgoing edge. */
export function hasChild(graph: WorkflowGraph, nodeId: string, handle?: StepHandle) {
  return graph.edges.some((edge) => edge.source === nodeId && edge.sourceHandle === handle);
}

/** Appends a node below its parent and connects it. */
export function addNode(
  graph: WorkflowGraph,
  parentId: string,
  kind: Exclude<WorkflowNodeKind, 'trigger'>,
  handle?: StepHandle,
  /** Pass one to know the new step's id (e.g. to open its panel). */
  id = createId(kind),
  /** A condition's step, when not Condition. */
  block?: StepId,
): WorkflowGraph {
  const parent = graph.nodes.find((node) => node.id === parentId);
  if (!parent) return graph;

  const handles = handlesOf(graph, parent).map((each) => each.id);
  const index = handle === undefined ? -1 : handles.indexOf(handle);
  const data = newNodeData(kind, block);
  const centre = parent.position.x + widthOf(graph, parent) / 2 + branchOffset(index, handles.length);
  const x = centre - widthOf(graph, { id, kind, data }) / 2;

  // A step through a container's body sits in it; any other sits where its parent does.
  const parentInside = handle === BODY && stepOf(parent.data)?.container ? parent.id : parent.parentId;

  return {
    nodes: [
      ...graph.nodes,
      {
        id,
        kind,
        ...(parentInside === undefined ? {} : { parentId: parentInside }),
        position: { x, y: parent.position.y + ROW_GAP },
        data,
      },
    ],
    edges: [...graph.edges, { id: `e-${parentId}-${id}`, source: parentId, target: id, sourceHandle: handle }],
  };
}

/** A new step on a link, where its lower step was; that step and all below it move down a row, onto its first path. */
export function insertNode(
  graph: WorkflowGraph,
  edgeId: string,
  kind: Exclude<WorkflowNodeKind, 'trigger'>,
  id = createId(kind),
  block?: StepId,
): WorkflowGraph {
  const edge = graph.edges.find((each) => each.id === edgeId);
  const target = edge && graph.nodes.find((each) => each.id === edge.target);
  if (!edge || !target) return graph;

  const data = newNodeData(kind, block);
  const width = widthOf(graph, { id, kind, data });
  const node: WorkflowNode = {
    id,
    kind,
    ...(target.parentId === undefined ? {} : { parentId: target.parentId }),
    position: { x: target.position.x + widthOf(graph, target) / 2 - width / 2, y: target.position.y },
    data,
  };
  const handle = handlesOf(graph, node)[0]?.id;
  // Positions are absolute: a container's body steps move with it.
  const below = new Set(
    [target.id, ...descendantsOf(graph, target.id)].flatMap((each) => [each, ...containedIn(graph, each)]),
  );
  const next = {
    nodes: [
      ...graph.nodes.map((each) =>
        below.has(each.id) ? { ...each, position: { ...each.position, y: each.position.y + ROW_GAP } } : each,
      ),
      node,
    ],
    edges: [
      ...graph.edges.map((each) => (each.id === edgeId ? { ...each, id: `e-${edge.source}-${id}`, target: id } : each)),
      { id: `e-${id}-${target.id}`, source: id, target: target.id, sourceHandle: handle },
    ],
  };
  return handle === undefined ? next : placeChildren(next, id, width);
}

/** The step's links to steps below, a container's body aside: one per path in use. */
const pathsOut = (graph: WorkflowGraph, node: WorkflowNode) =>
  graph.edges.filter(
    (edge) => edge.source === node.id && !(edge.sourceHandle === BODY && stepOf(node.data)?.container),
  );

/**
 * What removing these steps, in this order, does beyond them: `cuts`, others left unlinked (two paths in use, or a
 * body's steps); `unconditional`, a branching step's one path linked up, so its steps then run every time.
 */
export function deleteEffects(graph: WorkflowGraph, nodeIds: string[]) {
  const effects = { cuts: false, unconditional: false };
  let next = graph;
  for (const id of nodeIds) {
    const node = next.nodes.find((each) => each.id === id);
    if (node) {
      const paths = pathsOut(next, node).length;
      const body = stepOf(node.data)?.container ? [...containedIn(next, id)] : [];
      const linkedIn = next.edges.filter((edge) => edge.target === id).length === 1;
      if (paths > 1 || body.some((each) => !nodeIds.includes(each))) effects.cuts = true;
      if (node.kind === 'condition' && paths === 1 && linkedIn) effects.unconditional = true;
    }
    next = removeNode(next, id);
  }
  return effects;
}

/** Removes a step (never the trigger); with one path in use, the step below takes its place, linked to the step above. */
export function removeNode(graph: WorkflowGraph, nodeId: string): WorkflowGraph {
  const node = graph.nodes.find((n) => n.id === nodeId);
  if (!node || node.kind === 'trigger') return graph;

  const incoming = graph.edges.filter((edge) => edge.target === nodeId);
  const out = pathsOut(graph, node);
  const into = incoming.length === 1 && out.length === 1 ? incoming[0] : undefined;
  const lower = into && graph.nodes.find((each) => each.id === out[0].target);
  const shift = new Map<string, { dx: number; dy: number }>();
  if (into && lower) {
    // Centred where the removed step was, as `insertNode()` centred that step on it.
    const delta = {
      dx: node.position.x + widthOf(graph, node) / 2 - widthOf(graph, lower) / 2 - lower.position.x,
      dy: node.position.y - lower.position.y,
    };
    for (const id of [lower.id, ...descendantsOf(graph, lower.id)]) {
      for (const each of [id, ...containedIn(graph, id)]) shift.set(each, delta);
    }
  }

  return {
    // The steps of a removed container sit where it did.
    nodes: graph.nodes
      .filter((n) => n.id !== nodeId)
      .map((n) => {
        const delta = shift.get(n.id);
        const placed = delta ? { ...n, position: { x: n.position.x + delta.dx, y: n.position.y + delta.dy } } : n;
        if (placed.parentId !== nodeId) return placed;
        const moved = { ...placed, parentId: node.parentId };
        if (moved.parentId === undefined) delete moved.parentId;
        return moved;
      }),
    edges: graph.edges.flatMap((edge) => {
      if (into && lower && edge === into) {
        return [{ ...edge, id: `e-${edge.source}-${lower.id}`, target: lower.id }];
      }
      return edge.source === nodeId || edge.target === nodeId ? [] : [edge];
    }),
  };
}

/** Ids of every node below `nodeId`, following edges. */
export function descendantsOf(graph: WorkflowGraph, nodeId: string) {
  const found = new Set<string>();
  const queue = [nodeId];
  while (queue.length) {
    const id = queue.shift()!;
    for (const edge of graph.edges) {
      if (edge.source === id && !found.has(edge.target)) {
        found.add(edge.target);
        queue.push(edge.target);
      }
    }
  }
  return found;
}

/** Ids of the steps in a container's body, nested bodies too (`parentId` chain). */
export function containedIn(graph: Pick<WorkflowGraph, 'nodes'>, containerId: string) {
  const parentOf = new Map(graph.nodes.map((node) => [node.id, node.parentId]));
  const inside = (id: string) => {
    const seen = new Set<string>();
    for (let at = parentOf.get(id); at && !seen.has(at); at = parentOf.get(at)) {
      if (at === containerId) return true;
      seen.add(at);
    }
    return false;
  };
  return new Set(graph.nodes.filter((node) => inside(node.id)).map((node) => node.id));
}

/** A step to a new place; a container's body steps move by as much as it moved from `from`, where the canvas drew it. */
export function moveNode(
  graph: WorkflowGraph,
  nodeId: string,
  position: { x: number; y: number },
  from?: { x: number; y: number },
): WorkflowGraph {
  const node = graph.nodes.find((each) => each.id === nodeId);
  if (!node) return graph;
  // Not from its stored position: `spacedPositions()` may draw it lower than stored.
  const dx = position.x - (from ?? node.position).x;
  const dy = position.y - (from ?? node.position).y;
  const body = containedIn(graph, nodeId);
  return {
    ...graph,
    nodes: graph.nodes.map((each) => {
      if (each.id === nodeId) return { ...each, position };
      return body.has(each.id) ? { ...each, position: { x: each.position.x + dx, y: each.position.y + dy } } : each;
    }),
  };
}

/** Room between a container's body box and the steps in it. */
const BODY_PADDING = 24;

/** The box behind a container's body, around its drawn cards and nested boxes; null for an empty body. */
export function containerBounds(
  graph: WorkflowGraph,
  containerId: string,
  positionOf: (id: string) => { x: number; y: number },
  heightOf: (id: string) => number,
): { x: number; y: number; width: number; height: number } | null {
  const rects = graph.nodes
    .filter((node) => node.parentId === containerId)
    .flatMap((node) => {
      const { x, y } = positionOf(node.id);
      const own = { x, y, width: widthOf(graph, node), height: heightOf(node.id) };
      const inner = node.id === containerId ? null : containerBounds(graph, node.id, positionOf, heightOf);
      return inner ? [own, inner] : [own];
    });
  if (!rects.length) return null;
  const left = Math.min(...rects.map((rect) => rect.x)) - BODY_PADDING;
  const top = Math.min(...rects.map((rect) => rect.y)) - BODY_PADDING;
  const right = Math.max(...rects.map((rect) => rect.x + rect.width)) + BODY_PADDING;
  const bottom = Math.max(...rects.map((rect) => rect.y + rect.height)) + BODY_PADDING;
  return { x: left, y: top, width: right - left, height: bottom - top };
}

/**
 * Same steps, settings and links; where the cards sit doesn't count. Compares configs as given, while PHP
 * `GraphSchema::same()` sanitizes them first, so it may see a change the server won't.
 */
export function sameLogic(a: WorkflowGraph, b: WorkflowGraph) {
  return logicKey(a) === logicKey(b);
}

function logicKey(graph: WorkflowGraph) {
  return JSON.stringify(
    sortedKeys({
      nodes: graph.nodes.map(({ id, kind, parentId, data }) => ({ id, kind, parentId, data })),
      edges: graph.edges,
    }),
  );
}

/** Config objects may list their keys in any order, so they're sorted before comparing. */
function sortedKeys(value: unknown): unknown {
  if (Array.isArray(value)) return value.map(sortedKeys);
  if (value && typeof value === 'object') {
    return Object.fromEntries(
      Object.keys(value)
        .sort()
        .map((key) => [key, sortedKeys((value as Record<string, unknown>)[key])]),
    );
  }
  return value;
}

/** Applies `change` to one node's data. */
function updateNodeData(
  graph: WorkflowGraph,
  nodeId: string,
  change: (data: WorkflowNodeData) => WorkflowNodeData,
): WorkflowGraph {
  return {
    ...graph,
    nodes: graph.nodes.map((node) => (node.id === nodeId ? { ...node, data: change(node.data) } : node)),
  };
}

/** Sets how many times a step tries again; 0 removes the setting. */
export function updateNodeRetries(graph: WorkflowGraph, nodeId: string, retries: number): WorkflowGraph {
  return updateNodeData(graph, nodeId, (data) => {
    const next = { ...data };
    delete next.retries;
    return retries > 0 ? { ...next, retries } : next;
  });
}

/** Sets a due-date trigger's timing; undefined removes it. */
export function updateNodeDue(graph: WorkflowGraph, nodeId: string, due: DueSetting | undefined): WorkflowGraph {
  return updateNodeData(graph, nodeId, (data) => {
    const next = { ...data };
    delete next.due;
    return due ? { ...next, due } : next;
  });
}

/**
 * New settings; a path they no longer have (a deleted Switch case) loses its edge, and the steps under it stay unlinked.
 * When the paths change, the step keeps its centre as its width changes and the steps under it move under their paths.
 */
export function updateNodeConfig(graph: WorkflowGraph, nodeId: string, config: Record<string, unknown>): WorkflowGraph {
  const before = graph.nodes.find((each) => each.id === nodeId);
  const next = updateNodeData(graph, nodeId, (data) => ({ ...data, config }));
  const node = next.nodes.find((each) => each.id === nodeId);
  const stepDef = node && stepOf(node.data);
  if (!before || !node || !stepDef || stepDef.inactive) return next;
  const handles = stepDef.handles(config).map((handle) => handle.id);
  const kept = new Set(handles);
  const edges = next.edges.filter(
    (edge) => edge.source !== nodeId || edge.sourceHandle === undefined || kept.has(edge.sourceHandle),
  );
  const linked = edges.length === next.edges.length ? next : { ...next, edges };
  const old = handlesOf(graph, before).map((handle) => handle.id);
  return old.join('\n') === handles.join('\n') ? linked : placeChildren(linked, nodeId, nodeWidth(old.length));
}

/**
 * Re-centres a step whose width changed and puts each step under it beneath its path (or its centre), moving what
 * hangs below by the same amount. A step the user had moved by hand goes back under its path.
 */
function placeChildren(graph: WorkflowGraph, nodeId: string, oldWidth: number): WorkflowGraph {
  const parent = graph.nodes.find((each) => each.id === nodeId)!;
  const width = widthOf(graph, parent);
  const shifts = new Map<string, number>([[nodeId, (oldWidth - width) / 2]]);
  const left = parent.position.x + shifts.get(nodeId)!;
  const handles = handlesOf(graph, parent).map((handle) => handle.id);
  const byId = new Map(graph.nodes.map((each) => [each.id, each]));
  for (const edge of graph.edges) {
    const child = edge.source === nodeId ? byId.get(edge.target) : undefined;
    if (!child) continue;
    // A step's one unnamed path is under its centre.
    const index = edge.sourceHandle === undefined ? -1 : handles.indexOf(edge.sourceHandle);
    const centre = left + width / 2 + branchOffset(index, handles.length);
    const delta = centre - widthOf(graph, child) / 2 - child.position.x;
    // Positions are absolute: a container's body steps, even ones not linked yet, move with it.
    for (const id of [child.id, ...descendantsOf(graph, child.id)]) {
      for (const each of [id, ...containedIn(graph, id)]) shifts.set(each, delta);
    }
  }
  return {
    ...graph,
    nodes: graph.nodes.map((each) => {
      const delta = shifts.get(each.id);
      return delta ? { ...each, position: { ...each.position, x: each.position.x + delta } } : each;
    }),
  };
}

/** How many steps hang under one of the step's paths. */
export function stepsUnder(graph: WorkflowGraph, nodeId: string, handle: StepHandle) {
  const edge = graph.edges.find((each) => each.source === nodeId && each.sourceHandle === handle);
  return edge ? 1 + descendantsOf(graph, edge.target).size : 0;
}

/** Chooses (or swaps) a trigger's or action's step: config reset, links and body steps fitted to the new step's paths. */
export function setNodeStep(graph: WorkflowGraph, nodeId: string, stepId: StepId): WorkflowGraph {
  const before = graph.nodes.find((each) => each.id === nodeId);
  const next = updateNodeData(graph, nodeId, (data) => withStep(data, stepId));
  const node = next.nodes.find((each) => each.id === nodeId);
  if (!before || !node) return next;
  const now = stepOf(node.data);
  const from = (edge: WorkflowGraph['edges'][number]) => edge.source === nodeId;

  let edges = next.edges;
  if (now?.ends) edges = edges.filter((edge) => !from(edge));
  else if (now?.container) {
    edges = edges.map((edge) =>
      from(edge) && edge.sourceHandle === undefined ? { ...edge, sourceHandle: DONE } : edge,
    );
  } else {
    // A container's done step stays as the one step below; its body steps stay on the canvas, unlinked.
    edges = edges.flatMap((edge) => {
      if (!from(edge) || edge.sourceHandle === undefined) return [edge];
      return edge.sourceHandle === DONE ? [{ ...edge, sourceHandle: undefined }] : [];
    });
  }
  const nodes = now?.container
    ? next.nodes
    : next.nodes.map((each) => {
        if (each.parentId !== nodeId) return each;
        const moved = { ...each, parentId: node.parentId };
        if (moved.parentId === undefined) delete moved.parentId;
        return moved;
      });
  const linked = { nodes, edges };
  return JSON.stringify(edges) === JSON.stringify(next.edges)
    ? linked
    : placeChildren(linked, nodeId, widthOf(graph, before));
}

/**
 * Steps in reading order: the trigger, then down the flow, a step's paths in its handles' order (a condition's Yes
 * path before its No path). Steps not linked to the trigger come last, as stored.
 */
export function stepsInOrder(graph: WorkflowGraph): WorkflowGraph['nodes'] {
  const byId = new Map(graph.nodes.map((node) => [node.id, node]));
  const children = (id: string) => {
    const node = byId.get(id);
    const order = node ? handlesOf(graph, node).map((each) => each.id) : [];
    const rank = (handle?: StepHandle) => (handle === undefined ? -1 : order.indexOf(handle));
    return graph.edges
      .filter((edge) => edge.source === id)
      .sort((a, b) => rank(a.sourceHandle) - rank(b.sourceHandle))
      .map((edge) => edge.target);
  };

  const seen = new Set<string>();
  const ordered: WorkflowGraph['nodes'] = [];
  const visit = (id: string) => {
    const node = byId.get(id);
    if (!node || seen.has(id)) return;
    seen.add(id);
    ordered.push(node);
    children(id).forEach(visit);
  };
  graph.nodes.filter((node) => node.kind === 'trigger').forEach((node) => visit(node.id));
  return [...ordered, ...graph.nodes.filter((node) => !seen.has(node.id))];
}

/** The workflow's trigger step id, or null: it defines `trigger.<fact>`. */
export const triggerOf = (graph: WorkflowGraph) =>
  graph.nodes.find((node) => node.kind === 'trigger')?.data.block ?? null;
