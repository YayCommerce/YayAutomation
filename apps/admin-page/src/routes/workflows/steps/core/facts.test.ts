import meta from '@test-meta';
import type { WorkflowGraph } from '@yaymatik/types';
import { afterEach, describe, expect, it, vi } from 'vitest';

/** Another plugin's trigger with a fact, as PHP's catalog sends it. */
const pointsTrigger = {
  kind: 'trigger',
  plugin: 'acme',
  provides: ['customer'],
  category: 'customer',
  label: 'Customer earned points',
  description: 'When a customer gets reward points.',
  icon: '',
  summary: '',
  onError: 'stop',
  fields: [],
  outputs: [],
  facts: [{ key: 'trigger.points', label: 'Points earned', type: 'number', valueType: 'number', conditional: true }],
};

async function load() {
  vi.resetModules();
  const automation = meta.automation;
  window.yayMatikMeta = {
    ...meta,
    automation: {
      ...automation,
      plugins: [...automation.plugins, { id: 'acme', label: 'Acme', description: '', active: true, logo: '' }],
      steps: { ...automation.steps, acme_points: pointsTrigger },
    },
  } as unknown as Window['yayMatikMeta'];
  return {
    ...(await import('./variables')),
    ...(await import('./data')),
    ...(await import('../../model/validation')),
  };
}

const graphOn = (trigger: string, note = '') =>
  ({
    nodes: [
      { id: 't', kind: 'trigger', position: { x: 0, y: 0 }, data: { block: trigger, config: {} } },
      { id: 'a', kind: 'action', position: { x: 0, y: 170 }, data: { block: 'add_order_note', config: { note } } },
    ],
    edges: [{ id: 'e1', source: 't', target: 'a' }],
  }) as unknown as WorkflowGraph;
const graph = graphOn('acme_points');

describe('trigger facts', () => {
  afterEach(() => {
    window.yayMatikMeta = meta as unknown as Window['yayMatikMeta'];
  });

  it('come first in Insert variable, pass the tag check and can be compared in a condition', async () => {
    const { availableVariables, tagError, fieldByKey } = await load();

    expect(
      availableVariables(
        graph,
        'a',
        () => [],
        () => null,
        () => null,
      )[0],
    ).toEqual({
      key: 'trigger.points',
      label: 'Points earned',
      type: 'number',
      block: false,
    });
    // Whether the trigger has the fact is the workflow's check: the next test.
    expect(
      tagError(['You got {{ trigger.points }} points', '{{ trigger.nope }}', '{{ trigger.order.nope }}']),
    ).toBeNull();
    expect(tagError(['{{ order.nope }}'])).not.toBeNull();
    expect(fieldByKey('trigger.points', 'acme_points')).toMatchObject({ type: 'number', conditional: true });
    expect(fieldByKey('trigger.points', 'order_created')).toBeUndefined();
  });

  it('are data of their own trigger only, in the editor check as on the server', async () => {
    const { validateWorkflow, itemLabel } = await load();
    const codes = (trigger: string) =>
      validateWorkflow({ name: 'A', graph: graphOn(trigger, 'You got {{ trigger.points }} points') })
        .filter((issue) => issue.nodeId === 'a')
        .map((issue) => issue.code);

    expect(codes('acme_points')).not.toContain('invalid_config');
    expect(codes('order_status_changed')).toContain('invalid_config');
    expect(
      validateWorkflow({ name: 'A', graph: graphOn('acme_points', '{{ trigger.nope }}') }).find((i) => i.nodeId === 'a')
        ?.code,
    ).toBe('invalid_config');
    expect(
      validateWorkflow({ name: 'A', graph: graphOn('acme_points', '{{ trigger.order }}') }).find(
        (i) => i.nodeId === 'a',
      )?.code,
    ).toBe('invalid_config');
    expect(
      validateWorkflow({ name: 'A', graph: graphOn('order_created', '{{ trigger.order.nope }}') }).find(
        (i) => i.nodeId === 'a',
      )?.code,
    ).toBe('invalid_config');
    expect(itemLabel('trigger')).toBe('Trigger');
  });

  it.runIf('webhook_received' in meta.automation.steps)(
    'of a learned nested body pass even where they start like a data item',
    async () => {
      const { validateWorkflow } = await load();
      const learned = graphOn('webhook_received');
      learned.nodes[0]!.data.config = { fields: [{ key: 'customer.phone_alt', type: 'text', sample: '1' }] };
      learned.nodes[1]!.data = {
        block: 'set_variable',
        config: { name: 'phone', type: 'text', value: '{{ trigger.customer.phone_alt }}' },
      };

      expect(validateWorkflow({ name: 'A', graph: learned }).filter((i) => i.nodeId === 'a')).toEqual([]);
    },
  );
});
