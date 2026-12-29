import type { WorkflowGraph } from '@yaymatik/types';
import { describe, expect, it } from 'vitest';

import { addNode, setNodeStep } from '../../model/graph';
import { toFlowEdges } from './flow';

/** Order paid → Add order note → an empty action; condition `x` links to that action on path `p1`. */
const graph = (block: string): WorkflowGraph => {
  let next: WorkflowGraph = {
    nodes: [{ id: 't', kind: 'trigger', position: { x: 0, y: 0 }, data: { block: 'order_paid', config: {} } }],
    edges: [],
  };
  next = setNodeStep(addNode(next, 't', 'action', undefined, 'a'), 'a', 'add_order_note');
  next = addNode(next, 'a', 'action', undefined, 'b');
  next.nodes.push({ id: 'x', kind: 'condition', position: { x: 0, y: 500 }, data: { block, config: {} } });
  next.edges.push({ id: 'e-x-y', source: 'x', target: 'b', sourceHandle: 'p1' });
  return next;
};

describe('toFlowEdges', () => {
  it('gives the editor’s lines a "+" and the read-only canvases none', () => {
    const types = (editing: boolean) =>
      Object.fromEntries(toFlowEdges(graph('condition'), { editing }).map((edge) => [edge.id, edge.type]));
    expect(types(true)).toMatchObject({ 'e-t-a': 'insertable', 'e-a-b': 'insertable' });
    expect(new Set(Object.values(types(false)))).toEqual(new Set(['curved']));
  });

  // Only Lite has a condition it can't read: A/B split.
  it.runIf(!!window.yayMatikMeta.automation.inactiveSteps.ab_split)(
    'gives no "+" under a condition this site can’t read',
    () => {
      const edge = toFlowEdges(graph('ab_split'), { editing: true }).find((each) => each.id === 'e-x-y');
      expect(edge?.type).toBe('curved');
    },
  );
});
