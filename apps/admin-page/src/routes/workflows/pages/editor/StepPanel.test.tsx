import { act } from 'react';
import { criteriaFeatures } from '@edition/criteria';
import { useStore } from '@tanstack/react-form';
import type { Workflow, WorkflowGraph, WorkflowIssue } from '@yaymatik/types';
import { createRoot, type Root } from 'react-dom/client';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { addNode, updateNodeConfig, updateNodeRetries } from '../../model/graph';
import { sameIssues, validateWorkflow, withServerIssues } from '../../model/validation';
import type { Feedback } from '../../steps/core/fields/feedback';
import { findTemplate } from '../../templates';
import { StepPanel } from './StepPanel';
import { useStepPanel } from './useStepPanel';
import { useWorkflowForm, WorkflowFormContext, type WorkflowForm } from './useWorkflowForm';

const highValueOrderAlert = findTemplate('high-value-order-alert')!;

// Another plugin's due-date trigger in the catalog, before the step registry reads it.
vi.hoisted(() => {
  const automation = window.yayMatikMeta.automation;
  automation.plugins = [
    ...automation.plugins,
    { id: 'acme', label: 'Acme Rewards', description: '', active: true, logo: '' },
  ];
  automation.steps = {
    ...automation.steps,
    acme_reward_expires: {
      ...automation.steps.order_created!,
      plugin: 'acme',
      label: 'Reward expires',
      description: 'Starts before, on or after a reward expires.',
      icon: '',
      summary: '',
      provides: ['customer'],
      fields: [],
      testPick: '',
      due: { label: 'Reward expiry', type: 'date', when: ['before', 'on', 'after'] },
    },
  };
});

// Pro features of the form, the schema and the pickers: groups, comparing with another field, custom field rules.
const pro = criteriaFeatures.groups;

// Tells React this is a test, so `act()` flushes updates without warnings.
(globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }).IS_REACT_ACT_ENVIRONMENT = true;

const live = (): WorkflowGraph => structuredClone(highValueOrderAlert.graph);

type Editor = { form: WorkflowForm; panel: ReturnType<typeof useStepPanel> };

/** The editor's form and panel, without the canvas and the requests around them. */
function Harness({
  graph,
  editor,
  feedback = 'none',
  serverIssues = [],
  warning,
}: {
  graph: WorkflowGraph;
  editor: Partial<Editor>;
  feedback?: Feedback;
  /** What the server found in `graph`. */
  serverIssues?: WorkflowIssue[];
  warning?: string;
}) {
  const form = useWorkflowForm({ draft: graph, graph } as Workflow);
  const panel = useStepPanel(form, () => {});
  Object.assign(editor, { form, panel });
  const open = panel.panel;
  // As the editor finds them.
  const issues = useStore(
    form.store,
    (state) =>
      withServerIssues(
        validateWorkflow({ name: 'Test', graph: state.values.graph }),
        { graph, issues: serverIssues },
        state.values.graph,
      ),
    sameIssues,
  );
  return (
    <WorkflowFormContext.Provider value={form}>
      {open && (
        <div data-testid="panel">
          <StepPanel
            key={`${open.nodeId}:${panel.formVersion}`}
            workflowId="1"
            nodeId={open.nodeId}
            picking={open.picking}
            feedback={feedback}
            issue={issues.find((issue) => issue.nodeId === open.nodeId)}
            warning={warning}
            closable
            onPick={() => {}}
            onSwap={() => {}}
            onClose={() => {}}
          />
        </div>
      )}
    </WorkflowFormContext.Provider>
  );
}

/** What a discard does to the editor: the form and the open panel go back to `graph`. */
const discardTo = (editor: Editor, graph: WorkflowGraph) =>
  act(() => {
    editor.form.reset({ graph });
    editor.panel.reset(graph);
  });

const inputValues = () =>
  [...container.querySelectorAll('input, textarea')].map((el) => (el as HTMLInputElement).value);

let container: HTMLDivElement;
let root: Root;

beforeEach(() => {
  container = document.createElement('div');
  document.body.append(container);
  root = createRoot(container);
});

afterEach(() => {
  act(() => root.unmount());
  container.remove();
});

const mount = (
  graph: WorkflowGraph,
  nodeId: string,
  feedback?: Feedback,
  serverIssues?: WorkflowIssue[],
  warning?: string,
) => {
  const editor: Partial<Editor> = {};
  act(() =>
    root.render(
      // The cart trigger's notes link to Settings.
      <MemoryRouter>
        <Harness graph={graph} editor={editor} feedback={feedback} serverIssues={serverIssues} warning={warning} />
      </MemoryRouter>,
    ),
  );
  act(() => editor.panel!.setPanel({ nodeId, picking: false }));
  return editor as Editor;
};

describe('Retries', () => {
  const retries = () => container.querySelector<HTMLElement>('#step-retries');

  it('is offered for a step that can be tried again, and not for the others', () => {
    mount(live(), 'email');
    expect(retries()).not.toBeNull();
    expect(container.textContent).toContain('Retries');
    act(() => root.unmount());
    root = createRoot(container);
    mount(live(), 'condition');
    expect(retries()).toBeNull();
  });

  it('shows the saved count and writes a change into the node, 0 removing it', () => {
    const editor = mount(updateNodeRetries(live(), 'email', 2), 'email');
    expect(retries()!.textContent).toBe('2 times');

    const node = () => editor.form.state.values.graph.nodes.find((each) => each.id === 'email')!;
    act(() => editor.form.setFieldValue('graph', (graph) => updateNodeRetries(graph, 'email', 0)));
    expect(node().data).not.toHaveProperty('retries');
  });
});

describe('a due-date trigger’s timing', () => {
  /** The template on the due-date trigger, with `due` as saved. */
  const onDue = (due?: { when: 'before' | 'on' | 'after'; days?: number }): WorkflowGraph => {
    const graph = live();
    graph.nodes[0]!.data = { block: 'acme_reward_expires', config: {}, ...(due ? { due } : {}) };
    return graph;
  };
  const days = () => container.querySelector<HTMLInputElement>('#step-due-days');
  const choice = () => container.querySelector<HTMLElement>('[aria-label="Before, on or after"]');
  const trigger = (editor: Editor) => editor.form.state.values.graph.nodes[0]!.data;
  const type = (text: string) =>
    act(() => {
      Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')!.set!.call(days(), text);
      days()!.dispatchEvent(new Event('input', { bubbles: true }));
    });

  it('shows the saved days and choice, worded for the number', () => {
    mount(onDue({ when: 'before', days: 3 }), 'trigger');
    expect(container.textContent).toContain('When');
    expect(days()!.value).toBe('3');
    expect(choice()!.textContent).toBe('days before');
    expect(container.textContent).toContain('Counted in whole days from Reward expiry. Runs start at 8:00 store time.');
  });

  it('writes typed days into the node, singular for one', () => {
    const editor = mount(onDue({ when: 'after', days: 3 }), 'trigger') as Editor;
    type('1');
    expect(trigger(editor).due).toEqual({ when: 'after', days: 1 });
    expect(choice()!.textContent).toBe('day after');
    type('');
    expect(trigger(editor).due).toEqual({ when: 'after' });
  });

  it('has no days box on the day', () => {
    mount(onDue({ when: 'on' }), 'trigger');
    expect(days()).toBeNull();
    expect(choice()!.textContent).toBe('On the day');
  });

  it('labels the control that is there: the days box, or the choice on the day', () => {
    const labelled = () =>
      container.querySelector(`#${container.querySelector('label[for^="step-due-"]')!.getAttribute('for')}`);
    mount(onDue({ when: 'before', days: 3 }), 'trigger');
    expect(labelled()).toBe(days());
    act(() => root.unmount());
    root = createRoot(container);
    mount(onDue({ when: 'on' }), 'trigger');
    expect(labelled()).toBe(choice());
  });

  it('says what is missing under the row, not at the top', () => {
    mount(onDue(), 'trigger', 'review');
    expect(container.textContent).toContain(
      'Choose when the workflow starts: how many days before or after the date, or on the day.',
    );
    expect(notice()).toBeNull();
  });

  it('isn’t drawn for another trigger', () => {
    mount(live(), 'trigger');
    expect(choice()).toBeNull();
  });
});

describe('discarding draft changes with a step panel open', () => {
  it('shows the discarded step’s saved values in a field form', () => {
    const draft = updateNodeConfig(live(), 'email', {
      ...live().nodes.find((node) => node.id === 'email')!.data.config,
      subject: 'Draft subject',
    });
    const editor = mount(draft, 'email');
    expect(inputValues()).toContain('Draft subject');

    discardTo(editor, live());

    expect(inputValues()).not.toContain('Draft subject');
    expect(inputValues()).toContain(live().nodes.find((node) => node.id === 'email')!.data.config.subject);
  });

  it('shows the saved rules in the condition form', () => {
    const draft = updateNodeConfig(live(), 'condition', {
      match: 'all',
      rules: [{ field: 'order.total', operator: 'greater_or_equal', value: '900' }],
    });
    const editor = mount(draft, 'condition');
    expect(inputValues()).toContain('900');

    discardTo(editor, live());

    expect(inputValues()).not.toContain('900');
    expect(inputValues()).toContain('500');
  });

  it('goes back from the step picker to the step’s settings', () => {
    const editor = mount(live(), 'email');
    act(() => editor.panel.setPanel({ nodeId: 'email', picking: true }));

    discardTo(editor, live());

    expect(editor.panel.panel).toEqual({ nodeId: 'email', picking: false });
  });

  it('closes the panel of a step that only the draft had', () => {
    const draft = addNode(live(), 'email', 'action', undefined, 'extra');
    const editor = mount(draft, 'extra');
    expect(container.querySelector('[data-testid="panel"]')).not.toBeNull();

    discardTo(editor, live());

    expect(editor.panel.panel).toBeNull();
    expect(container.querySelector('[data-testid="panel"]')).toBeNull();
  });
});

describe('reopening a saved Generate coupon', () => {
  const withCoupon = (config: Record<string, unknown>) => {
    const graph = addNode(live(), 'email', 'action', undefined, 'coupon');
    graph.nodes.find((node) => node.id === 'coupon')!.data = { block: 'generate_coupon', config };
    return graph;
  };
  const saved = {
    discount_type: 'percent',
    amount: 30,
    expiry_days: 30,
    minimum_spend: null,
    individual_use: false,
    limit_to_customer: true,
    code_prefix: 'YM',
  };

  it.each([
    ['as PHP saves it', saved],
    ['saved with numbers as text', { ...saved, amount: '30', expiry_days: '30', minimum_spend: '' }],
  ])('shows no errors and keeps the draft clean (%s)', (_, config) => {
    const graph = withCoupon(config);
    // Shows field errors, as for a step left unfinished.
    const editor = mount(graph, 'coupon', 'review');
    expect(inputValues()).toContain('30');
    act(() => editor.panel.setPanel(null));
    act(() => editor.panel.setPanel({ nodeId: 'coupon', picking: false }));

    expect(container.querySelector('[aria-invalid="true"]')).toBeNull();
    expect(container.textContent).not.toMatch(/Invalid type|Expected/);
    expect(editor.form.state.values.graph).toBe(graph);
  });
});

describe('an issue only the server found', () => {
  it('shows under its field', () => {
    const graph = addNode(live(), 'email', 'action', undefined, 'coupon');
    graph.nodes.find((node) => node.id === 'coupon')!.data = {
      block: 'generate_coupon',
      config: { discount_type: 'percent', amount: 150, expiry_days: 30, minimum_spend: null },
    };
    const issue = {
      code: 'invalid_config',
      message: 'Enter a percentage from 1 to 100.',
      field: 'amount',
      nodeId: 'coupon',
    } as const;
    mount(graph, 'coupon', 'review', [issue]);

    const amount = container.querySelector('#step-field-amount')!;
    expect(amount.getAttribute('aria-invalid')).toBe('true');
    expect(amount.closest('[data-slot="field"]')?.textContent ?? container.textContent).toContain(issue.message);
    expect(container.querySelectorAll('[aria-invalid="true"]')).toHaveLength(1);
  });
});

describe('a warning from the server', () => {
  it('shows a line in the step’s panel', () => {
    mount(live(), 'email', 'none', [], 'This step can set off this workflow’s own trigger.');
    expect(container.textContent).toContain('This step can set off this workflow’s own trigger.');
  });
});

describe('cart tracking being off', () => {
  it('leaves the warning to the trigger notes, without a red notice', () => {
    const graph = live();
    const trigger = graph.nodes.find((node) => node.kind === 'trigger')!;
    trigger.data = { block: 'cart_abandoned', config: {} };
    const issue = { code: 'cart_tracking_off', message: 'Turn on cart tracking.', nodeId: trigger.id } as const;
    mount(graph, trigger.id, 'review', [issue]);

    expect(container.textContent).toContain('Cart tracking is off, so this trigger never starts.');
    expect(container.textContent).not.toContain(issue.message);
  });
});

/** The panel's error notice above the form, if any. */
const notice = () => container.querySelector('[data-slot="alert"]')?.textContent ?? null;

describe('a step issue in its panel', () => {
  const sendEmail = (message: string) => {
    // Send email on the No path; Generate coupon under the alert on the Yes path.
    let graph = addNode(live(), 'condition', 'action', 'otherwise', 'customer');
    graph = addNode(graph, 'email', 'action', undefined, 'coupon');
    const data = (id: string) => graph.nodes.find((node) => node.id === id)!;
    data('coupon').data = { block: 'generate_coupon', config: { discount_type: 'percent', amount: 10 } };
    data('customer').data = {
      block: 'send_email',
      config: { to: '{{ customer.email }}', subject: 'Thanks', heading: '', message },
    };
    return graph;
  };

  it('shows a variable issue under the field that holds the tag', () => {
    mount(sendEmail('<p>Your code: {{ steps.coupon.code }}</p>'), 'customer', 'review');

    const message = [...container.querySelectorAll('[data-slot="field"]')].find((field) =>
      field.querySelector('label')?.textContent?.startsWith('Message'),
    )!;
    expect(message.textContent).toContain('{{ steps.coupon.code }} needs the Generate coupon step above this one.');
    expect(message.querySelector('.yaymatik-rich-editor.ring-destructive')).not.toBeNull();
    expect(notice()).toBeNull();
  });

  it('says in the To help to use Send internal email for staff and partners', () => {
    mount(sendEmail('<p>Hi</p>'), 'customer', 'review');

    const to = [...container.querySelectorAll('[data-slot="field"]')].find(
      (field) => field.querySelector('label')?.textContent?.trim() === 'To',
    )!;
    expect(to.textContent).toContain('Use Send internal email for staff and partners.');
  });

  it('stays quiet while the step is being set up', () => {
    mount(sendEmail('<p>{{ steps.coupon.code }}</p>'), 'customer', 'none');
    expect(container.textContent).not.toContain('needs the Generate coupon step');
  });

  it("shows a condition's rule error once, in its rule", () => {
    const graph = live();
    graph.nodes.find((node) => node.id === 'condition')!.data.config = {
      match: 'all',
      rules: [{ field: 'order.total', operator: 'greater_or_equal', value: '', valueType: 'value' }],
    };
    mount(graph, 'condition', 'review');

    expect(container.textContent).toContain('Enter a value for Order total.');
    expect(notice()).toBeNull();
  });

  it('shows an issue no field of the form holds at the top', () => {
    const issue = {
      code: 'invalid_config',
      message: 'Order data isn’t available at this step.',
      field: 'rules',
      nodeId: 'condition',
    } as const;
    mount(live(), 'condition', 'review', [issue]);
    expect(notice()).toBe(issue.message);
  });

  it.runIf(pro)('shows an issue that names its rule under that rule, not at the top', () => {
    const graph = live();
    graph.nodes.find((node) => node.id === 'condition')!.data.config = {
      match: 'all',
      rules: [
        { field: 'order.total', operator: 'greater_than', value: '1', valueType: 'value' },
        { field: 'order.meta', key: '_order_total', operator: 'is_not_empty', value: '', valueType: 'value' },
      ],
    };
    const issue = {
      code: 'invalid_config',
      message: 'This custom field is protected. Choose another one.',
      field: 'rules',
      rule: [1] as number[],
      nodeId: 'condition',
    } as const;
    mount(graph, 'condition', 'review', [issue]);
    expect(notice()).toBeNull();
    expect(container.textContent).toContain(issue.message);
  });
});

describe('a workflow saved before a trigger had its newer settings', () => {
  /** `aria-checked` of the switch this label names; throws when there is none. */
  const switchState = (label: string) => {
    const tag = [...container.querySelectorAll('label')].find((el) => el.textContent === label);
    const control = tag && document.getElementById(tag.htmlFor);
    if (!control) throw new Error(`No switch labelled "${label}"`);
    return control.getAttribute('aria-checked');
  };

  /** `live()` with this trigger as 1.0 stored it. */
  const savedWith = (block: string, config: Record<string, unknown>): WorkflowGraph => {
    const graph = live();
    const trigger = graph.nodes.find((node) => node.id === 'trigger')!;
    trigger.data = { ...trigger.data, block, config };
    return graph;
  };

  it('opens Order status changed with "Run once per order" off and changes nothing', () => {
    const graph = savedWith('order_status_changed', { from: [], to: ['completed'], only_checkout: false });
    const editor = mount(graph, 'trigger');

    expect(switchState('Run once per order')).toBe('false');
    expect(editor.form.state.isDirty).toBe(false);
    expect(editor.form.state.values.graph).toEqual(graph);
  });

  it.runIf(pro)('opens Customer inactive with "Stop when the customer orders again" off and changes nothing', () => {
    const graph = savedWith('customer_inactive', { days: 90 });
    const editor = mount(graph, 'trigger');

    expect(switchState('Stop when the customer orders again')).toBe('false');
    expect(editor.form.state.isDirty).toBe(false);
    expect(editor.form.state.values.graph).toEqual(graph);
  });

  it.runIf(pro).each([
    [{ days: 90 }, false],
    [{ days: 30 }, true],
  ])('asks before swapping Customer inactive saved as %j: %s', (config, asks) => {
    const editor = mount(savedWith('customer_inactive', config), 'trigger');
    act(() => editor.panel.setPanel({ nodeId: 'trigger', picking: true }));
    const button = (label: string) =>
      [...container.querySelectorAll('button')].find((el) => el.textContent?.includes(label))!;
    act(() => button('WooCommerce').click());
    act(() => button('Order created').click());

    expect(document.body.textContent?.includes('Change the trigger?')).toBe(asks);
  });
});
