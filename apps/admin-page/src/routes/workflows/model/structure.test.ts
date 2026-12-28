import type { WorkflowGraph } from '@yaymatik/types';
import { describe, expect, it } from 'vitest';

import { conditionSteps } from '../steps';
import { findTemplate } from '../templates';
import { canAddUnder, structureErrors } from './structure';

const highValueOrderAlert = findTemplate('high-value-order-alert')!;

const base = (): WorkflowGraph => structuredClone(highValueOrderAlert.graph);
/** Steps and edges by id, so editing the template doesn't change what a test covers. */
const node = (graph: WorkflowGraph, id: string) => graph.nodes.find((n) => n.id === id)!;

describe('structureErrors', () => {
  it('accepts a valid tree', () => {
    expect(structureErrors(base())).toEqual([]);
  });

  it('rejects an unknown step', () => {
    const graph = base();
    node(graph, 'email').data.block = 'nope' as never;
    expect(structureErrors(graph)).toEqual(['Step "email": unknown step "nope"']);
  });

  it('rejects a step of the wrong kind', () => {
    const graph = base();
    node(graph, 'email').data.block = 'order_created';
    expect(structureErrors(graph)).toEqual(['Step "email": step "order_created" isn\'t a action']);
  });

  it('rejects a condition without its step', () => {
    const graph = base();
    node(graph, 'condition').data.block = null;
    expect(structureErrors(graph)).toEqual(['Step "condition": a condition needs its step']);
  });

  it('needs exactly one trigger', () => {
    const graph = base();
    graph.nodes.push({ ...node(graph, 'trigger'), id: 'trigger2' });
    expect(structureErrors(graph)).toContain('Needs exactly one trigger (found 2)');
  });

  it('rejects a duplicate step id', () => {
    const graph = base();
    node(graph, 'email').id = 'condition';
    expect(structureErrors(graph)[0]).toBe('Invalid or duplicate step id "condition"');
  });

  it('rejects a condition edge without a branch, and a second parent', () => {
    const graph = base();
    graph.edges.find((e) => e.id === 'e-condition-email')!.sourceHandle = undefined;
    graph.edges.push({ id: 'e-trigger-email', source: 'trigger', target: 'email' });
    expect(structureErrors(graph)).toEqual([
      'Invalid connection "e-condition-email" (condition → email)',
      'Invalid connection "e-trigger-email" (trigger → email)',
    ]);
  });

  it('takes only the handles a step declares', () => {
    const graph = base();
    graph.edges.find((e) => e.id === 'e-condition-email')!.sourceHandle = 'maybe';
    graph.edges.find((e) => e.id === 'e-trigger-condition')!.sourceHandle = 'then';
    expect(structureErrors(graph)).toEqual([
      'Invalid connection "e-trigger-condition" (trigger → condition)',
      'Invalid connection "e-condition-email" (condition → email)',
    ]);
  });

  it('rejects a parent that is not a container', () => {
    const graph = base();
    node(graph, 'email').parentId = 'condition';
    node(graph, 'trigger').parentId = 'condition';
    expect(structureErrors(graph)).toEqual([
      'Step "trigger": invalid container "condition"',
      'Step "email": invalid container "condition"',
      'Invalid connection "e-trigger-condition" (trigger → condition)',
      'Invalid connection "e-condition-email" (condition → email)',
    ]);
  });

  it("takes the paths a Switch's settings have, and none out of Stop", () => {
    const graph = base();
    const rules = node(graph, 'condition').data.config;
    node(graph, 'condition').data = { block: 'switch', config: { cases: [{ id: 'Case-A', label: '', ...rules }] } };
    graph.edges.find((e) => e.id === 'e-condition-email')!.sourceHandle = 'Case-A';
    expect(structureErrors(graph)).toEqual([]);

    node(graph, 'condition').data.config = { cases: [{ id: 'case-b', label: '', ...rules }] };
    expect(structureErrors(graph)).toEqual(['Invalid connection "e-condition-email" (condition → email)']);

    node(graph, 'condition').data.config = { cases: [{ id: 'Case-A', label: '', ...rules }] };
    node(graph, 'email').data = { block: 'stop', config: { reason: '' } };
    graph.nodes.push({
      ...node(graph, 'email'),
      id: 'after',
      data: { block: 'add_order_note', config: { note: 'x' } },
    });
    graph.edges.push({ id: 'e-email-after', source: 'email', target: 'after' });
    expect(structureErrors(graph)).toEqual(['Invalid connection "e-email-after" (email → after)']);
  });
});

describe('canAddUnder', () => {
  const lite = !!window.yayMatikMeta.automation.inactiveSteps.ab_split;

  it('offers "+" under a step that runs on, not under Stop or a split the free plugin keeps as saved', () => {
    expect(canAddUnder('trigger', { block: null, config: {} })).toBe(false);
    expect(canAddUnder('action', { block: 'set_variable', config: {} })).toBe(true);
    expect(canAddUnder('condition', { block: 'switch', config: {} })).toBe(true);
    expect(canAddUnder('action', { block: 'stop', config: {} })).toBe(false);
    expect(canAddUnder('condition', { block: 'ab_split', config: {} })).toBe(!lite);
  });

  it('lists Switch among the conditions to add; A/B split only with Pro', () => {
    expect(conditionSteps.map((stepDef) => stepDef.id)).toEqual(
      lite ? ['condition', 'switch'] : ['condition', 'switch', 'ab_split'],
    );
  });
});
