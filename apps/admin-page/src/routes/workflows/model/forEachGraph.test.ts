import type { WorkflowGraph } from '@yaymatik/types';
import { describe, expect, it } from 'vitest';

import { toFlowNodes } from '../shared/canvas/flow';
import {
  addNode,
  BRANCH_OFFSET,
  containedIn,
  containerBounds,
  handlesOf,
  moveNode,
  nodeWidth,
  ROW_GAP,
  setNodeStep,
  updateNodeConfig,
} from './graph';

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
