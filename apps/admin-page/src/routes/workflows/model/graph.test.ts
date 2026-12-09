import type { WorkflowGraph } from '@yaymatik/types';
import { describe, expect, it } from 'vitest';

import highValueOrderAlert from '../templates/high-value-order-alert';
import {
  addNode,
  BRANCH_OFFSET,
  CARD_WIDTH,
  descendantsOf,
  handlesOf,
  hasChild,
  moveNode,
  removeNode,
  ROW_GAP,
  sameLogic,
  setNodeStep,
  stepsInOrder,
  stepsUnder,
  updateNodeConfig,
} from './graph';

const base = (): WorkflowGraph => structuredClone(highValueOrderAlert.graph);

describe('addNode', () => {
  it('appends an action below its parent and links it', () => {
    const graph = addNode(base(), 'email', 'action', undefined, 'next');
    const email = graph.nodes.find((node) => node.id === 'email')!;
    const next = graph.nodes.find((node) => node.id === 'next')!;
    expect(next.kind).toBe('action');
    expect(next.position).toEqual({ x: email.position.x, y: email.position.y + ROW_GAP });
    expect(next.data.block).toBeNull();
    expect(graph.edges).toContainEqual({
      id: 'e-email-next',
      source: 'email',
      target: 'next',
      sourceHandle: undefined,
    });
  });

  it('offsets a condition branch to its side', () => {
    const graph = addNode(
      addNode(base(), 'condition', 'action', 'otherwise', 'other'),
      'condition',
      'action',
      'then',
      'yes',
    );
    const condition = graph.nodes.find((node) => node.id === 'condition')!;
    const other = graph.nodes.find((node) => node.id === 'other')!;
    const yes = graph.nodes.find((node) => node.id === 'yes')!;
    expect(other.position.x).toBe(condition.position.x + BRANCH_OFFSET);
    expect(yes.position.x).toBe(condition.position.x - BRANCH_OFFSET);
    expect(graph.edges.at(-2)?.sourceHandle).toBe('otherwise');
  });

  it('puts a new step where its parent sits', () => {
    const graph = base();
    graph.nodes.find((node) => node.id === 'email')!.parentId = 'loop';
    const next = addNode(graph, 'email', 'action', undefined, 'next').nodes.at(-1)!;
    expect(next.parentId).toBe('loop');
    expect('parentId' in addNode(base(), 'email', 'action', undefined, 'next').nodes.at(-1)!).toBe(false);
  });

  it('returns the same graph for an unknown parent', () => {
    const graph = base();
    expect(addNode(graph, 'missing', 'action')).toBe(graph);
  });
});

describe('removeNode', () => {
  it('removes the step and its edges, leaving steps below unlinked', () => {
    const graph = removeNode(base(), 'condition');
    expect(graph.nodes.map((node) => node.id)).toEqual(['trigger', 'email']);
    expect(graph.edges).toEqual([]);
  });

  it('moves the steps of a removed container to where it sat', () => {
    const graph = base();
    graph.nodes.find((node) => node.id === 'email')!.parentId = 'condition';
    expect(removeNode(graph, 'condition').nodes.find((node) => node.id === 'email')).not.toHaveProperty('parentId');

    graph.nodes.find((node) => node.id === 'condition')!.parentId = 'outer';
    expect(removeNode(graph, 'condition').nodes.find((node) => node.id === 'email')!.parentId).toBe('outer');
  });

  it('never removes the trigger', () => {
    const graph = base();
    expect(removeNode(graph, 'trigger')).toBe(graph);
  });
});

describe('graph queries and updates', () => {
  it('hasChild checks the handle', () => {
    const graph = base();
    expect(hasChild(graph, 'condition', 'then')).toBe(true);
    expect(hasChild(graph, 'condition', 'otherwise')).toBe(false);
  });

  it('descendantsOf follows edges', () => {
    expect([...descendantsOf(base(), 'trigger')]).toEqual(['condition', 'email']);
  });

  it('moveNode changes only the position', () => {
    const graph = moveNode(base(), 'email', { x: 5, y: 6 });
    expect(graph.nodes.find((node) => node.id === 'email')!.position).toEqual({ x: 5, y: 6 });
  });

  it('updateNodeConfig replaces the config', () => {
    const graph = updateNodeConfig(base(), 'email', { subject: 'Hi' });
    expect(graph.nodes.find((node) => node.id === 'email')!.data.config).toEqual({ subject: 'Hi' });
  });

  it('setNodeStep swaps the step and resets the config to its defaults', () => {
    const graph = setNodeStep(base(), 'email', 'add_order_note');
    const data = graph.nodes.find((node) => node.id === 'email')!.data;
    expect(data.block).toBe('add_order_note');
    expect(data.config).not.toHaveProperty('subject');
  });

  it('setNodeStep to a step that ends the run unlinks the steps below it', () => {
    const graph = setNodeStep(addNode(base(), 'email', 'action', undefined, 'next'), 'email', 'stop');
    expect(graph.edges.some((edge) => edge.source === 'email')).toBe(false);
    expect(graph.nodes.some((node) => node.id === 'next')).toBe(true);
  });
});

describe('stepsInOrder', () => {
  const ids = (graph: WorkflowGraph) => stepsInOrder(graph).map((node) => node.id);

  it('reads from the trigger down', () => {
    const graph = base();
    graph.nodes.reverse();
    expect(ids(graph)).toEqual(['trigger', 'condition', 'email']);
  });

  it('puts the Yes path before the No path, and unlinked steps last', () => {
    const graph = addNode(
      addNode(base(), 'condition', 'action', 'otherwise', 'no'),
      'trigger',
      'action',
      undefined,
      'x',
    );
    graph.edges = graph.edges.filter((edge) => edge.target !== 'x');
    graph.edges.reverse();
    expect(ids(graph)).toEqual(['trigger', 'condition', 'email', 'no', 'x']);
  });
});

describe('sameLogic', () => {
  it('ignores where the cards sit', () => {
    const moved = moveNode(base(), 'email', { x: 999, y: 999 });
    expect(sameLogic(base(), moved)).toBe(true);
  });

  it('ignores the order of config keys', () => {
    const graph = base();
    const reordered = structuredClone(graph);
    const node = reordered.nodes.find((n) => Object.keys(n.data.config).length > 1)!;
    node.data.config = Object.fromEntries(Object.entries(node.data.config).reverse());
    expect(sameLogic(graph, reordered)).toBe(true);
  });

  it('sees a changed setting, step or link', () => {
    const graph = base();
    const email = graph.nodes.find((node) => node.id === 'email')!;
    expect(sameLogic(graph, updateNodeConfig(graph, 'email', { ...email.data.config, subject: 'Other' }))).toBe(false);
    expect(sameLogic(graph, addNode(graph, 'email', 'action', undefined, 'next'))).toBe(false);
    expect(sameLogic(graph, { ...graph, edges: graph.edges.slice(1) })).toBe(false);
    const inside = structuredClone(graph);
    inside.nodes.find((node) => node.id === 'email')!.parentId = 'loop';
    expect(sameLogic(graph, inside)).toBe(false);
  });
});

describe('paths that depend on settings', () => {
  /** The template's condition as a Switch with cases `vip` (to the email) and `big`. */
  const withSwitch = () => {
    const graph = base();
    const condition = graph.nodes.find((n) => n.id === 'condition')!;
    const rules = condition.data.config;
    condition.data = {
      block: 'switch',
      config: {
        cases: [
          { id: 'vip', label: 'VIP', ...rules },
          { id: 'big', label: '', ...rules },
        ],
      },
    };
    graph.edges.find((e) => e.source === 'condition')!.sourceHandle = 'vip';
    return graph;
  };

  it('adds a Switch, with one case ready', () => {
    const graph = addNode(base(), 'email', 'condition', undefined, 'next', 'switch');
    const added = graph.nodes.at(-1)!;
    expect(added.data.block).toBe('switch');
    expect(handlesOf(graph, added).map((handle) => handle.label)).toEqual(['Case 1', 'Otherwise']);
  });

  it('spreads the steps under three paths a card apart', () => {
    let graph = withSwitch();
    graph = addNode(graph, 'condition', 'action', 'big', 'under-big');
    graph = addNode(graph, 'condition', 'action', 'default', 'under-default');
    const x = (id: string) => graph.nodes.find((n) => n.id === id)!.position.x;
    expect(x('under-big')).toBe(x('condition'));
    expect(x('under-default') - x('under-big')).toBe(2 * BRANCH_OFFSET);
    expect(2 * BRANCH_OFFSET).toBeGreaterThan(CARD_WIDTH);
  });

  it('drops the edge of a deleted case; the steps under it stay, unlinked', () => {
    const graph = withSwitch();
    expect(stepsUnder(graph, 'condition', 'vip')).toBe(1 + descendantsOf(graph, 'email').size);
    const config = graph.nodes.find((n) => n.id === 'condition')!.data.config as { cases: { id: string }[] };
    const next = updateNodeConfig(graph, 'condition', { cases: config.cases.filter((item) => item.id !== 'vip') });
    expect(next.edges.some((e) => e.source === 'condition')).toBe(false);
    expect(next.nodes.map((n) => n.id)).toEqual(graph.nodes.map((n) => n.id));
  });

  it('keeps every edge when a case is renamed or moved', () => {
    const graph = withSwitch();
    const config = graph.nodes.find((n) => n.id === 'condition')!.data.config as { cases: { label: string }[] };
    const moved = { cases: [{ ...config.cases[1] }, { ...config.cases[0], label: 'Gold' }] };
    expect(updateNodeConfig(graph, 'condition', moved).edges).toEqual(graph.edges);
  });

  it.runIf(!!window.yayMatikMeta.automation.inactiveSteps.ab_split)(
    "numbers the saved paths of a step this site can't read",
    () => {
      const graph = base();
      graph.nodes.find((n) => n.id === 'condition')!.data = { block: 'ab_split', config: {} };
      graph.edges.find((e) => e.source === 'condition')!.sourceHandle = 'variant-x';
      expect(
        handlesOf(
          graph,
          graph.nodes.find((n) => n.id === 'condition')!,
        ),
      ).toEqual([{ id: 'variant-x', label: 'Path 1' }]);
    },
  );
});
