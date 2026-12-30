import { createContext, useMemo, type CSSProperties } from 'react';
import type { Edge, Node } from '@xyflow/react';
import type { WorkflowGraph, WorkflowNodeData, WorkflowNodeKind } from '@yaymatik/types';

import { containerBounds } from '../../model/graph';
import { canAddUnder } from '../../model/structure';
import { factsOf, loopItemOf, outputsOf, stepOf } from '../../steps';
import { fieldSource, type FieldSource } from '../../steps/core/data';
import { fieldsAt } from '../../steps/core/variables';

type CanvasGraph = Pick<WorkflowGraph, 'edges'> & { fieldsOf: (nodeId: string) => FieldSource };

/** What the canvas cards read: the fields at each for their summaries, the edges for their paths (`handlesOf()`). */
export const CanvasGraphContext = createContext<CanvasGraph>({ edges: [], fieldsOf: () => fieldSource(null) });

/** Same value while only cards move, so a drag doesn't redraw every card. */
export function useCanvasGraph(graph: WorkflowGraph): CanvasGraph {
  // Positions left out: what the fields depend on, compared by value.
  const shape = JSON.stringify(graph.nodes.map(({ id, kind, parentId, data }) => ({ id, kind, parentId, data })));
  return useMemo(() => {
    const nodes = JSON.parse(shape) as WorkflowGraph['nodes'];
    return {
      edges: graph.edges,
      fieldsOf: (nodeId: string) => fieldsAt({ nodes, edges: graph.edges }, nodeId, outputsOf, loopItemOf, factsOf),
    };
  }, [graph.edges, shape]);
}

/** ReactFlow node typed by our data + kind. `type` picks the component from `nodeTypes`. */
export type FlowNode = Node<WorkflowNodeData, WorkflowNodeKind>;

/** The box behind a container's body steps (`LoopBody`): drawn only, never stored. */
export type BodyNode = Node<{ width: number; height: number }, 'loopBody'>;

export type CanvasNode = FlowNode | BodyNode;

/** A card's height before it is measured: its least height. */
const CARD_HEIGHT = 86;

// ReactFlow ships unlayered CSS, so Tailwind utilities can't override it; its CSS variables and
// inline styles can.
export const lineColor = 'color-mix(in oklab, var(--muted-foreground) 55%, transparent)';

/** Id of the arrowhead marker every edge ends with, defined by `EdgeArrowDefs`. */
export const EDGE_ARROW_ID = 'yaymatik-edge-arrow';

export const canvasStyle = {
  '--xy-background-color': 'var(--muted)',
  '--xy-edge-stroke-default': lineColor,
} as CSSProperties;

/** Where an edge leaves a card: a small grey tab hanging under its bottom edge. */
export const sourceHandleStyle: CSSProperties = {
  width: 24,
  height: 7,
  minWidth: 0,
  minHeight: 0,
  border: 0,
  borderRadius: '0 0 6px 6px',
  background: lineColor,
  transform: 'translate(-50%, 100%)',
};

/** Where an edge arrives: invisible, the arrow points at the card itself. */
export const targetHandleStyle: CSSProperties = {
  width: 1,
  height: 1,
  minWidth: 0,
  minHeight: 0,
  border: 0,
  opacity: 0,
  transform: 'translate(-50%, 0)',
};

/**
 * Least room between a card's bottom and the top of a step below it: the edge and the "+" button.
 * What `ROW_GAP` leaves under an 86px card.
 */
const MIN_EDGE_GAP = 84;

/**
 * Where to draw each step: pushed down when it sits closer than `MIN_EDGE_GAP` below its parent's
 * bottom (a card grew, e.g. a condition with several criteria). Parents are placed first, so a push
 * reaches the steps below. Never moves a step up; stored positions stay as they are.
 *
 * @param heights Measured card heights by node id; a card not measured yet pushes nothing.
 */
export function spacedPositions(graph: WorkflowGraph, heights: Record<string, number | undefined>) {
  const parent = new Map(graph.edges.map((edge) => [edge.target, edge.source]));
  const children = new Map<string, string[]>();
  for (const { source, target } of graph.edges) children.set(source, [...(children.get(source) ?? []), target]);
  const stored = new Map(graph.nodes.map((node) => [node.id, node.position]));

  const placed = new Map<string, { x: number; y: number }>();
  const queue = graph.nodes.filter((node) => !parent.has(node.id)).map((node) => node.id);
  for (const id of queue) placed.set(id, stored.get(id)!);
  while (queue.length) {
    const id = queue.shift()!;
    const { y } = placed.get(id)!;
    const height = heights[id];
    for (const child of children.get(id) ?? []) {
      const position = stored.get(child);
      if (!position || placed.has(child)) continue;
      const min = height === undefined ? -Infinity : y + height + MIN_EDGE_GAP;
      placed.set(child, { x: position.x, y: Math.max(position.y, min) });
      queue.push(child);
    }
  }
  return placed;
}

/** Canvas nodes: containers' body boxes, then the cards, spaced by measured `heights` (`spacedPositions`). */
export function toFlowNodes(graph: WorkflowGraph, heights: Record<string, number | undefined> = {}): CanvasNode[] {
  const positions = spacedPositions(graph, heights);
  const positionOf = (id: string) => positions.get(id) ?? graph.nodes.find((node) => node.id === id)!.position;
  const bodies = graph.nodes.flatMap((node): BodyNode[] => {
    const box = containerBounds(graph, node.id, positionOf, (id) => heights[id] ?? CARD_HEIGHT);
    if (!box) return [];
    return [
      {
        id: `body:${node.id}`,
        type: 'loopBody',
        position: { x: box.x, y: box.y },
        data: { width: box.width, height: box.height },
        zIndex: -1,
        selectable: false,
        draggable: false,
        deletable: false,
        focusable: false,
        style: { pointerEvents: 'none' },
      },
    ];
  });
  return [
    ...bodies,
    ...graph.nodes.map((node) => ({
      id: node.id,
      type: node.kind,
      position: positionOf(node.id),
      data: node.data,
      // Blocks keyboard delete (Backspace) for the trigger.
      deletable: node.kind !== 'trigger',
    })),
  ];
}

/** Not set up yet: no step chosen, or settings still missing (e.g. a condition with no criteria). */
function isPending(graph: WorkflowGraph, nodeId: string, data: WorkflowNodeData) {
  const stepDef = stepOf(data);
  return !stepDef || stepDef.firstError(data.config, fieldsAt(graph, nodeId, outputsOf, loopItemOf, factsOf)) !== null;
}

/**
 * The last stretch always runs straight down into the card, so the arrow lines up with it. In the
 * editor lines are dashed, and a line into a step that isn't set up yet runs until it is.
 */
export function toFlowEdges(graph: WorkflowGraph, { editing = false } = {}): Edge[] {
  const pending = new Set(graph.nodes.filter((node) => isPending(graph, node.id, node.data)).map((node) => node.id));
  const byId = new Map(graph.nodes.map((node) => [node.id, node]));
  const insertable = (id: string) => {
    const node = byId.get(id);
    return editing && !!node && canAddUnder(node.kind, node.data);
  };
  return graph.edges.map((edge) => ({
    id: edge.id,
    source: edge.source,
    target: edge.target,
    sourceHandle: edge.sourceHandle,
    type: insertable(edge.source) ? 'insertable' : 'curved',
    animated: editing && pending.has(edge.target),
    style: editing ? { strokeDasharray: '5 5', strokeWidth: 1.5 } : { strokeWidth: 1.5 },
    markerEnd: EDGE_ARROW_ID,
  }));
}
