import type { WorkflowGraph } from '@yaymatik/types';
import { describe, expect, it } from 'vitest';

import { findTemplate } from '../templates';
import {
  addNode,
  BRANCH_OFFSET,
  CARD_WIDTH,
  deleteEffects,
  descendantsOf,
  handlesOf,
  hasChild,
  insertNode,
  moveNode,
  nodeWidth,
  removeNode,
  ROW_GAP,
  sameLogic,
  setNodeStep,
  stepsInOrder,
  stepsUnder,
  updateNodeConfig,
  updateNodeRetries,
} from './graph';
import { structureErrors } from './structure';

const highValueOrderAlert = findTemplate('high-value-order-alert')!;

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
  it('links the step above to the step on the one path in use', () => {
    const graph = removeNode(base(), 'condition');
    expect(graph.nodes.map((node) => node.id)).toEqual(['trigger', 'email']);
    expect(graph.edges.map(({ source, target, sourceHandle }) => [source, target, sourceHandle])).toEqual([
      ['trigger', 'email', undefined],
    ]);
  });

  it('tells when a branching step’s one path will run every time', () => {
    expect(deleteEffects(base(), ['condition']).unconditional).toBe(true);
    expect(deleteEffects(base(), ['email']).unconditional).toBe(false);
    expect(deleteEffects(addNode(base(), 'condition', 'action', 'otherwise', 'other'), ['condition'])).toEqual({
      cuts: true,
      unconditional: false,
    });
    const bare = { ...base(), edges: base().edges.filter((edge) => edge.source !== 'condition') };
    expect(deleteEffects(bare, ['condition']).unconditional).toBe(false);
    const under = addNode(base(), 'email', 'action', undefined, 'next');
    expect(deleteEffects(under, ['email', 'condition']).unconditional).toBe(true);
    expect(deleteEffects(under, ['email']).unconditional).toBe(false);
    // Its No step goes first, so the Condition has one path left when it goes.
    const both = addNode(base(), 'condition', 'action', 'otherwise', 'other');
    expect(deleteEffects(both, ['other', 'condition'])).toEqual({ cuts: false, unconditional: true });
  });

  it('leaves the steps below unlinked when two paths are in use, and says so first', () => {
    const before = addNode(base(), 'condition', 'action', 'otherwise', 'other');
    expect(deleteEffects(before, ['condition']).cuts).toBe(true);
    expect(deleteEffects(base(), ['condition']).cuts).toBe(false);
    const graph = removeNode(before, 'condition');
    expect(graph.edges).toEqual([]);
    expect(at(graph, 'email').position).toEqual(at(before, 'email').position);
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

  it('updateNodeRetries writes a count above 0, and removes the setting at 0', () => {
    const three = updateNodeRetries(base(), 'email', 3);
    expect(three.nodes.find((node) => node.id === 'email')!.data.retries).toBe(3);
    const none = updateNodeRetries(three, 'email', 0);
    expect(none.nodes.find((node) => node.id === 'email')!.data).not.toHaveProperty('retries');
  });

  it('setNodeStep drops the retries the old step had', () => {
    const graph = setNodeStep(updateNodeRetries(base(), 'email', 3), 'email', 'add_order_note');
    expect(graph.nodes.find((node) => node.id === 'email')!.data).not.toHaveProperty('retries');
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

  it('widens a card for its paths', () => {
    expect(nodeWidth(0)).toBe(CARD_WIDTH);
    expect(nodeWidth(3)).toBe(CARD_WIDTH);
    expect(nodeWidth(6)).toBeGreaterThan(CARD_WIDTH);
    expect(nodeWidth(6) / 6).toBeGreaterThanOrEqual(80);
  });

  describe('steps under a Switch whose cases change', () => {
    type Cases = { cases: { id: string; label: string }[] };
    const casesOf = (graph: WorkflowGraph) => structuredClone(node(graph, 'condition').data.config as Cases).cases;
    const node = (graph: WorkflowGraph, id: string) => graph.nodes.find((n) => n.id === id)!;
    const centre = (graph: WorkflowGraph, id: string) =>
      node(graph, id).position.x + nodeWidth(handlesOf(graph, node(graph, id)).length) / 2;

    /** A Switch with four cases and a step under each path, the last of them with a step below it. */
    const fourCases = () => {
      let graph = withSwitch();
      const [vip, big] = casesOf(graph);
      graph = updateNodeConfig(graph, 'condition', {
        cases: [vip, big, { ...big, id: 'mid' }, { ...big, id: 'small' }],
      });
      for (const handle of ['big', 'mid', 'small', 'default']) {
        graph = addNode(graph, 'condition', 'action', handle, `under-${handle}`);
      }
      return addNode(graph, 'under-default', 'action', undefined, 'below-default');
    };

    /** Children in their paths' order sit left to right, a card apart at least, centred under the Switch. */
    const expectUnderTheirPaths = (graph: WorkflowGraph) => {
      const handles = handlesOf(graph, node(graph, 'condition')).map((handle) => handle.id);
      const children = handles.flatMap((handle) =>
        graph.edges.filter((e) => e.source === 'condition' && e.sourceHandle === handle).map((e) => e.target),
      );
      expect(children).toHaveLength(handles.length);
      const xs = children.map((id) => node(graph, id).position.x);
      xs.slice(1).forEach((x, index) => expect(x - xs[index]).toBeGreaterThanOrEqual(CARD_WIDTH));
      const centres = children.map((id) => centre(graph, id));
      expect((centres[0] + centres.at(-1)!) / 2).toBe(centre(graph, 'condition'));
    };

    it('places them under their paths, centred', () => {
      expectUnderTheirPaths(fourCases());
    });

    it('moves them, and what hangs below, when a case is added', () => {
      let graph = fourCases();
      const before = centre(graph, 'condition');
      const gap = node(graph, 'below-default').position.x - node(graph, 'under-default').position.x;
      const cases = casesOf(graph);
      graph = updateNodeConfig(graph, 'condition', { cases: [...cases, { ...cases[1], id: 'tiny' }] });
      graph = addNode(graph, 'condition', 'action', 'tiny', 'under-tiny');
      expectUnderTheirPaths(graph);
      expect(centre(graph, 'condition')).toBe(before);
      expect(node(graph, 'below-default').position.x - node(graph, 'under-default').position.x).toBe(gap);
    });

    it('moves them when the cases are reordered', () => {
      let graph = fourCases();
      graph = updateNodeConfig(graph, 'condition', { cases: casesOf(graph).reverse() });
      expectUnderTheirPaths(graph);
      expect(node(graph, 'under-small').position.x).toBeLessThan(node(graph, 'under-big').position.x);
    });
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

/** t → a → b → c, a straight line of actions. */
const line = (): WorkflowGraph => {
  let graph: WorkflowGraph = {
    nodes: [{ id: 't', kind: 'trigger', position: { x: 0, y: 0 }, data: { block: 'order_created', config: {} } }],
    edges: [],
  };
  for (const [parent, id] of [
    ['t', 'a'],
    ['a', 'b'],
    ['b', 'c'],
  ]) {
    graph = setNodeStep(addNode(graph, parent, 'action', undefined, id), id, 'add_order_note');
  }
  return graph;
};
const at = (graph: WorkflowGraph, id: string) => graph.nodes.find((node) => node.id === id)!;
const centre = (graph: WorkflowGraph, id: string) =>
  at(graph, id).position.x + nodeWidth(handlesOf(graph, at(graph, id)).length) / 2;

describe('insertNode', () => {
  it('puts the step where the lower one was and moves the steps below down a row', () => {
    const before = line();
    const graph = insertNode(before, 'e-a-b', 'action', 'n');
    expect(graph.edges.map(({ source, target, sourceHandle }) => [source, target, sourceHandle])).toEqual([
      ['t', 'a', undefined],
      ['a', 'n', undefined],
      ['b', 'c', undefined],
      ['n', 'b', undefined],
    ]);
    expect(at(graph, 'n').position).toEqual(at(before, 'b').position);
    expect(at(graph, 'n').data.block).toBeNull();
    for (const id of ['b', 'c']) expect(at(graph, id).position.y).toBe(at(before, id).position.y + ROW_GAP);
    expect(at(graph, 'a').position).toEqual(at(before, 'a').position);
    expect(structureErrors(graph)).toEqual([]);
  });

  it('keeps the upper step’s path', () => {
    const before = addNode(line(), 'c', 'condition', undefined, 'cond', 'condition');
    const linked = addNode(before, 'cond', 'action', 'otherwise', 'no');
    const graph = insertNode(linked, 'e-cond-no', 'action', 'n');
    expect(graph.edges.find((edge) => edge.target === 'n')).toMatchObject({
      source: 'cond',
      sourceHandle: 'otherwise',
    });
    expect(structureErrors(graph)).toEqual([]);
  });

  it('hangs the lower step from a Condition’s Yes path, under it', () => {
    const graph = insertNode(line(), 'e-a-b', 'condition', 'n', 'condition');
    expect(graph.edges.find((edge) => edge.source === 'n')).toMatchObject({ target: 'b', sourceHandle: 'then' });
    expect(centre(graph, 'b') - centre(graph, 'n')).toBe(-BRANCH_OFFSET);
    expect(centre(graph, 'c')).toBe(centre(graph, 'b'));
    expect(structureErrors(graph)).toEqual([]);
  });

  it('hangs the lower step from a Switch’s first case', () => {
    const graph = insertNode(line(), 'e-a-b', 'condition', 'n', 'switch');
    const first = handlesOf(graph, at(graph, 'n'))[0].id;
    expect(first).not.toBe('default');
    expect(graph.edges.find((edge) => edge.source === 'n')).toMatchObject({ target: 'b', sourceHandle: first });
    expect(structureErrors(graph)).toEqual([]);
  });

  it.runIf(!window.yayMatikMeta.automation.inactiveSteps.ab_split)(
    'hangs the lower step from an A/B split’s first variant',
    () => {
      const graph = insertNode(line(), 'e-a-b', 'condition', 'n', 'ab_split');
      const first = handlesOf(graph, at(graph, 'n'))[0].id;
      expect(graph.edges.find((edge) => edge.source === 'n')).toMatchObject({ target: 'b', sourceHandle: first });
      expect(structureErrors(graph)).toEqual([]);
    },
  );

  it('changes nothing for an unknown link', () => {
    const graph = line();
    expect(insertNode(graph, 'nope', 'action')).toBe(graph);
  });
});

describe('insert, then remove', () => {
  const kinds: [string, 'action' | 'condition', string | undefined][] = [
    ['an action', 'action', undefined],
    ['a Condition', 'condition', 'condition'],
    ['a Switch', 'condition', 'switch'],
    ...(window.yayMatikMeta.automation.inactiveSteps.ab_split
      ? []
      : ([['an A/B split', 'condition', 'ab_split']] as [string, 'condition', string][])),
  ];

  it.each(kinds)('gives back the same graph for %s', (_, kind, block) => {
    const before = line();
    const inserted = insertNode(before, 'e-a-b', kind, 'n', block);
    expect(removeNode(inserted, 'n')).toEqual(before);
  });

  it('gives back the same graph for a step chosen after the insert', () => {
    const before = line();
    const chosen = setNodeStep(insertNode(before, 'e-a-b', 'action', 'n'), 'n', 'add_order_note');
    expect(removeNode(chosen, 'n')).toEqual(before);
  });

  it('removes several steps at once, each linking its neighbours', () => {
    const before = line();
    const graph = ['a', 'b'].reduce((next, id) => removeNode(next, id), before);
    expect(graph.edges.map(({ source, target }) => `${source}→${target}`)).toEqual(['t→c']);
    expect(at(graph, 'c').position).toEqual(at(before, 'a').position);
    expect(structureErrors(graph)).toEqual([]);
  });

  it('leaves a step with no link in unlinked, and the steps below it where they are', () => {
    const before = removeNode(line(), 'a');
    const graph = { ...before, edges: before.edges.filter((edge) => edge.target !== 'b') };
    const removed = removeNode(graph, 'b');
    expect(removed.edges).toEqual([]);
    expect(at(removed, 'c').position).toEqual(at(graph, 'c').position);
  });
});
