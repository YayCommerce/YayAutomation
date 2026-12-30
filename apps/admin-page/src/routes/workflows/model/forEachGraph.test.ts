import type { WorkflowGraph } from '@yaymatik/types';
import { describe, expect, it } from 'vitest';

import { toFlowNodes } from '../shared/canvas/flow';
import {
  addNode,
  BRANCH_OFFSET,
  containedIn,
  containerBounds,
  deleteEffects,
  handlesOf,
  insertNode,
  moveNode,
  nodeWidth,
  removeNode,
  ROW_GAP,
  setNodeStep,
  updateNodeConfig,
} from './graph';
import { structureErrors } from './structure';

const at = (graph: WorkflowGraph, id: string) => graph.nodes.find((node) => node.id === id)!;
const centre = (graph: WorkflowGraph, id: string) =>
  at(graph, id).position.x + nodeWidth(handlesOf(graph, at(graph, id)).length) / 2;

/** Trigger `t` → `parent` (an action, or a Switch path) → For each `fe`: body `b1` → `b2`; `after` on its done path. */
function withLoop(graph: WorkflowGraph, parent: string, handle?: string): WorkflowGraph {
  let next = addNode(graph, parent, 'action', handle, 'fe');
  next = setNodeStep(next, 'fe', 'for_each');
  next = addNode(next, 'fe', 'action', 'body', 'b1');
  next = addNode(next, 'b1', 'action', undefined, 'b2');
  return addNode(next, 'fe', 'action', 'done', 'after');
}

const trigger = (): WorkflowGraph => ({
  nodes: [{ id: 't', kind: 'trigger', position: { x: 0, y: 0 }, data: { block: 'order_status_changed', config: {} } }],
  edges: [],
});

describe('a For each in the graph', () => {
  it('puts body steps in it and centres each path’s step under its handle, by `nodeWidth()`', () => {
    const graph = withLoop(trigger(), 't');
    expect(at(graph, 'b1').parentId).toBe('fe');
    expect(at(graph, 'b2').parentId).toBe('fe');
    expect(at(graph, 'after').parentId).toBeUndefined();
    expect(centre(graph, 'b1') - centre(graph, 'fe')).toBe(-BRANCH_OFFSET);
    expect(centre(graph, 'after') - centre(graph, 'fe')).toBe(BRANCH_OFFSET);
    expect(at(graph, 'b2').position.y - at(graph, 'b1').position.y).toBe(ROW_GAP);
  });

  it('drags its body steps by the same amount, in one edit; other steps stay', () => {
    const graph = withLoop(trigger(), 't');
    const moved = moveNode(graph, 'fe', { x: at(graph, 'fe').position.x + 40, y: at(graph, 'fe').position.y + 15 });
    for (const id of ['b1', 'b2']) {
      expect(at(moved, id).position).toEqual({ x: at(graph, id).position.x + 40, y: at(graph, id).position.y + 15 });
    }
    expect(at(moved, 'after').position).toEqual(at(graph, 'after').position);
    expect(moveNode(graph, 'b1', { x: 0, y: 0 }).nodes.filter((node) => node.id !== 'b1')).toEqual(
      graph.nodes.filter((node) => node.id !== 'b1'),
    );
  });

  it('drags its body by the drag only, when the canvas drew it lower than stored', () => {
    const graph = withLoop(trigger(), 't');
    const stored = at(graph, 'fe').position;
    const drawn = { x: stored.x, y: stored.y + 100 };
    const moved = moveNode(graph, 'fe', { x: drawn.x + 1, y: drawn.y + 1 }, drawn);
    expect(at(moved, 'fe').position).toEqual({ x: drawn.x + 1, y: drawn.y + 1 });
    expect(at(moved, 'b1').position).toEqual({ x: at(graph, 'b1').position.x + 1, y: at(graph, 'b1').position.y + 1 });
  });

  it('moves with its body when a Switch path above it is added', () => {
    let graph = addNode(trigger(), 't', 'condition', undefined, 'sw', 'switch');
    graph = withLoop(graph, 'sw', 'default');
    const offset = (id: string) => at(graph, id).position.x - at(graph, 'fe').position.x;
    const before = { b1: offset('b1'), b2: offset('b2'), after: offset('after') };
    const cases = (at(graph, 'sw').data.config as { cases: { id: string; label: string }[] }).cases;
    const next = updateNodeConfig(graph, 'sw', { cases: [...cases, { ...cases[0], id: 'more' }] });

    expect(at(next, 'fe').position.x).not.toBe(at(graph, 'fe').position.x);
    for (const id of ['b1', 'b2', 'after'] as const) {
      expect(at(next, id).position.x - at(next, 'fe').position.x).toBe(before[id]);
    }
  });

  it('lists its body steps, nested bodies too', () => {
    let graph = withLoop(trigger(), 't');
    graph = addNode(graph, 'b2', 'action', undefined, 'inner');
    graph = setNodeStep(graph, 'inner', 'for_each');
    graph = addNode(graph, 'inner', 'action', 'body', 'deep');
    expect([...containedIn(graph, 'fe')].sort()).toEqual(['b1', 'b2', 'deep', 'inner']);
    expect([...containedIn(graph, 'inner')]).toEqual(['deep']);
  });

  it('draws a box around its body steps, none for an empty body', () => {
    const graph = withLoop(trigger(), 't');
    const position = (id: string) => at(graph, id).position;
    const box = containerBounds(graph, 'fe', position, () => 86)!;
    expect(box.x).toBe(position('b1').x - 24);
    expect(box.y).toBe(position('b1').y - 24);
    expect(box.width).toBe(nodeWidth(0) + 48);
    expect(box.height).toBe(ROW_GAP + 86 + 48);
    expect(containerBounds(graph, 'after', position, () => 86)).toBeNull();
  });

  it('never gives React Flow a parentId: positions stay absolute, the box is drawn behind', () => {
    const nodes = toFlowNodes(withLoop(trigger(), 't'));
    expect(nodes.every((node) => node.parentId === undefined)).toBe(true);
    expect(nodes[0]).toMatchObject({ id: 'body:fe', type: 'loopBody', zIndex: -1, selectable: false });
    expect(nodes.filter((node) => node.type === 'loopBody')).toHaveLength(1);
  });
});

describe('inserting a step around a For each', () => {
  const edgeInto = (graph: WorkflowGraph, target: string) => graph.edges.find((edge) => edge.target === target)!.id;

  it('puts a step inserted on the body path in the body, and its steps below down a row', () => {
    const before = withLoop(trigger(), 't');
    const graph = insertNode(before, edgeInto(before, 'b1'), 'action', 'n');
    expect(at(graph, 'n').parentId).toBe('fe');
    expect(graph.edges.find((edge) => edge.target === 'n')!.sourceHandle).toBe('body');
    expect(at(graph, 'b2').position.y).toBe(at(before, 'b2').position.y + ROW_GAP);
    expect(at(graph, 'after').position).toEqual(at(before, 'after').position);
    expect(structureErrors(graph)).toEqual([]);
  });

  it('keeps a step inserted on the done path outside the body', () => {
    const before = withLoop(trigger(), 't');
    const graph = insertNode(before, edgeInto(before, 'after'), 'action', 'n');
    expect(at(graph, 'n').parentId).toBeUndefined();
    expect(graph.edges.find((edge) => edge.target === 'n')!.sourceHandle).toBe('done');
    expect(structureErrors(graph)).toEqual([]);
  });

  it('moves a For each with its body, unlinked body steps too, when a step goes in above it', () => {
    const before = withLoop(trigger(), 't');
    before.nodes.push({ ...at(before, 'b2'), id: 'loose' });
    const graph = insertNode(before, edgeInto(before, 'fe'), 'action', 'n');
    for (const id of ['fe', 'b1', 'b2', 'loose', 'after']) {
      expect(at(graph, id).position.y).toBe(at(before, id).position.y + ROW_GAP);
    }
    expect(structureErrors(graph)).toEqual([]);
  });
});

describe('swapping a step to or from For each', () => {
  /** t → s (Add order note) → below. */
  const plain = () => {
    let graph = setNodeStep(addNode(trigger(), 't', 'action', undefined, 's'), 's', 'add_order_note');
    graph = addNode(graph, 's', 'action', undefined, 'below');
    return setNodeStep(graph, 'below', 'add_order_note');
  };
  const linkOf = (graph: WorkflowGraph, target: string) => graph.edges.find((edge) => edge.target === target);

  it('plain → For each: the step below goes on the done path, under it, and the body is empty', () => {
    const graph = setNodeStep(plain(), 's', 'for_each');
    expect(linkOf(graph, 'below')).toMatchObject({ source: 's', sourceHandle: 'done' });
    expect(centre(graph, 'below') - centre(graph, 's')).toBe(BRANCH_OFFSET);
    expect(containedIn(graph, 's').size).toBe(0);
    expect(structureErrors(graph)).toEqual([]);
  });

  it('For each → plain: the done step stays linked; body steps leave the body, unlinked', () => {
    const graph = setNodeStep(withLoop(trigger(), 't'), 'fe', 'add_order_note');
    expect(linkOf(graph, 'after')).toMatchObject({ source: 'fe', sourceHandle: undefined });
    expect(centre(graph, 'after')).toBe(centre(graph, 'fe'));
    expect(linkOf(graph, 'b1')).toBeUndefined();
    expect(at(graph, 'b1').parentId).toBeUndefined();
    expect(at(graph, 'b2').parentId).toBeUndefined();
    expect(linkOf(graph, 'b2')).toMatchObject({ source: 'b1' });
    expect(structureErrors(graph)).toEqual([]);
  });

  it('For each → Stop: every link down goes, and body steps leave the body', () => {
    const graph = setNodeStep(withLoop(trigger(), 't'), 'fe', 'stop');
    expect(graph.edges.filter((edge) => edge.source === 'fe')).toEqual([]);
    expect(at(graph, 'b1').parentId).toBeUndefined();
    expect(structureErrors(graph)).toEqual([]);
  });

  it('For each in a body → plain: its body steps join the outer body', () => {
    let graph = withLoop(trigger(), 't');
    graph = addNode(graph, 'b2', 'action', undefined, 'inner');
    graph = setNodeStep(graph, 'inner', 'for_each');
    graph = addNode(graph, 'inner', 'action', 'body', 'deep');
    const swapped = setNodeStep(graph, 'inner', 'add_order_note');
    expect(at(swapped, 'deep').parentId).toBe('fe');
    expect(structureErrors(swapped)).toEqual([]);
  });

  it('plain → Stop: the link down goes', () => {
    const graph = setNodeStep(plain(), 's', 'stop');
    expect(linkOf(graph, 'below')).toBeUndefined();
    expect(structureErrors(graph)).toEqual([]);
  });

  it('a step whose plugin is off, saved with body and done links, keeps them as a For each', () => {
    const graph = withLoop(trigger(), 't');
    at(graph, 'fe').data = { block: 'acme_loop', config: {} };
    const swapped = setNodeStep(graph, 'fe', 'for_each');
    expect(swapped.edges.filter((edge) => edge.source === 'fe').map((edge) => edge.sourceHandle)).toEqual([
      'body',
      'done',
    ]);
    expect(structureErrors(swapped)).toEqual([]);
  });

  it('For each → For each changes no link', () => {
    const graph = withLoop(trigger(), 't');
    expect(setNodeStep(graph, 'fe', 'for_each').edges).toEqual(graph.edges);
  });
});

describe('removing a step around a For each', () => {
  const edgeInto = (graph: WorkflowGraph, target: string) => graph.edges.find((edge) => edge.target === target)!.id;

  it.each(['b1', 'b2', 'after', 'fe'])('gives back the same graph after a Condition inserted above %s', (target) => {
    const before = withLoop(trigger(), 't');
    const inserted = insertNode(before, edgeInto(before, target), 'condition', 'n', 'condition');
    expect(removeNode(inserted, 'n')).toEqual(before);
  });

  it('moves a For each up with its unlinked body steps when the step above it goes', () => {
    const before = withLoop(trigger(), 't');
    before.nodes.push({ ...at(before, 'b2'), id: 'loose' });
    const inserted = insertNode(before, edgeInto(before, 'fe'), 'action', 'n');
    expect(removeNode(inserted, 'n')).toEqual(before);
  });

  it('links the step above a removed For each to its done step; its body steps stay, unlinked', () => {
    const before = withLoop(trigger(), 't');
    const graph = removeNode(before, 'fe');
    expect(graph.edges.find((edge) => edge.target === 'after')).toMatchObject({ source: 't', sourceHandle: undefined });
    expect(graph.edges.find((edge) => edge.target === 'b1')).toBeUndefined();
    expect(at(graph, 'b1').parentId).toBeUndefined();
    expect(at(graph, 'after').position.y).toBe(at(before, 'fe').position.y);
    expect(centre(graph, 'after')).toBe(centre(before, 'fe'));
    expect(structureErrors(graph)).toEqual([]);
  });

  it('warns before a For each with body steps goes, unless they go too', () => {
    const graph = withLoop(trigger(), 't');
    expect(deleteEffects(graph, ['fe']).cuts).toBe(true);
    expect(deleteEffects(graph, ['fe', 'b1', 'b2']).cuts).toBe(false);
    expect(deleteEffects(graph, ['b1']).cuts).toBe(false);
    expect(deleteEffects(graph, ['fe']).unconditional).toBe(false);
  });

  it('removes a body step, linking the body path to the step below it', () => {
    const before = withLoop(trigger(), 't');
    const graph = removeNode(before, 'b1');
    expect(graph.edges.find((edge) => edge.target === 'b2')).toMatchObject({ source: 'fe', sourceHandle: 'body' });
    expect(at(graph, 'b2').parentId).toBe('fe');
    expect(at(graph, 'b2').position).toEqual(at(before, 'b1').position);
    expect(structureErrors(graph)).toEqual([]);
  });
});
