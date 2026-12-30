import type { RunStepRow, StepId, WorkflowGraph } from '@yaymatik/types';
import { __, _n, sprintf } from '@wordpress/i18n';

import { shortDayTime } from '@/lib/helpers/date.helper';
import { factsOf, loopItemOf, outputsOf, plainSummary, steps } from '../../steps';
import { workflowIds, workflowsText } from '../../steps/actions/stop-waiting-runs/schema';
import { fieldSource, type FieldSource } from '../../steps/core/data';
import { catalogLabel, optionLabel } from '../../steps/core/summary';
import { fillTemplate } from '../../steps/core/template';
import type { RunContext } from '../../steps/core/types';
import { fieldsAt } from '../../steps/core/variables';

const text = (value: unknown) => (typeof value === 'string' ? value : '');

// A run's rows share its graph: each step's fields are walked once.
const fieldsByGraph = new WeakMap<WorkflowGraph, Map<string, FieldSource>>();

const fieldsOfRow = (step: RunStepRow, run: RunContext): FieldSource => {
  if (!run.graph) return fieldSource(run.triggerId);
  const known = fieldsByGraph.get(run.graph) ?? new Map<string, FieldSource>();
  fieldsByGraph.set(run.graph, known);
  let fields = known.get(step.stepId);
  if (!fields) {
    fields = run.graph.nodes.some((node) => node.id === step.stepId)
      ? fieldsAt(run.graph, step.stepId, outputsOf, loopItemOf, factsOf)
      : fieldSource(run.triggerId);
    known.set(step.stepId, fields);
  }
  return fields;
};

/** The step's card text, from the config it ran with. */
const summary = (step: RunStepRow, run: RunContext) =>
  step.stepType && steps[step.stepType]
    ? plainSummary(steps[step.stepType].summary(step.input, fieldsOfRow(step, run)))
    : '';

type ResultText = (step: RunStepRow, run: RunContext) => string;

/** Most characters of a set value a result line shows; text may run to 1,000. */
const VALUE_MAX = 80;

const cut = (value: string) => {
  const chars = [...value.replace(/\s+/g, ' ').trim()];
  return chars.length > VALUE_MAX ? `${chars.slice(0, VALUE_MAX - 1).join('')}…` : chars.join('');
};

/** "Found 4 orders · total $90.00"; the list itself is never read. */
const found =
  (line: (count: number) => string, withTotal = false): ResultText =>
  (step) => {
    const count = Number(step.output.count);
    if (!Number.isFinite(count)) return '';
    const total = Number(step.output.total);
    if (!withTotal || step.output.total == null || !Number.isFinite(total)) return line(count);
    return sprintf(
      /* translators: 1: "Found 4 orders", 2: the orders' total as money, e.g. "$90.00" */
      __('%1$s · total %2$s', 'yaymatik-automation-for-woocommerce'),
      line(count),
      `${window.yayMatikMeta.wc.currencySymbol}${total.toFixed(2)}`,
    );
  };

/** Core's steps; another one may bring its own `result`. */
const results: Partial<Record<StepId, ResultText>> = {
  condition: (step) =>
    step.output.result === 'yes'
      ? __('Yes', 'yaymatik-automation-for-woocommerce')
      : __('No', 'yaymatik-automation-for-woocommerce'),
  wait: (step, run) => {
    if (step.status === 'waiting') {
      return run.waitUntil
        ? sprintf(
            /* translators: %s: date and time, e.g. "Oct 9 at 3:00 PM" */
            __('until %s', 'yaymatik-automation-for-woocommerce'),
            shortDayTime(run.waitUntil),
          )
        : '';
    }
    return step.finishedAt
      ? sprintf(
          /* translators: 1: how long it waited, e.g. "Wait 1 day"; 2: date and time, e.g. "Oct 9 at 3:00 PM" */
          __('%1$s, resumed %2$s', 'yaymatik-automation-for-woocommerce'),
          summary(step, run),
          shortDayTime(step.finishedAt),
        )
      : summary(step, run);
  },
  send_email: (step) =>
    sprintf(
      /* translators: %s: one or more email addresses, comma-separated */ __(
        'Sent to %s',
        'yaymatik-automation-for-woocommerce',
      ),
      text(step.output.to),
    ),
  send_internal_email: (step) =>
    sprintf(
      /* translators: %s: one or more email addresses, comma-separated */ __(
        'Sent to %s',
        'yaymatik-automation-for-woocommerce',
      ),
      Array.isArray(step.output.to) ? step.output.to.join(', ') : '',
    ),
  generate_coupon: (step) => text(step.output.code),
  find_coupon: (step) => text(step.output.code),
  stop_waiting_runs: (step) => {
    const count = Number(step.output.count);
    if (!Number.isFinite(count)) return '';
    const named = workflowsText(workflowIds(step.input.workflows).length);
    return testMark(step) === 'effect'
      ? sprintf(
          /* translators: 1: number of runs, 2: how many workflows, e.g. "2 workflows" */
          _n(
            'Would stop %1$d waiting run in %2$s',
            'Would stop %1$d waiting runs in %2$s',
            count,
            'yaymatik-automation-for-woocommerce',
          ),
          count,
          named,
        )
      : sprintf(
          /* translators: 1: number of runs, 2: how many workflows, e.g. "2 workflows" */
          _n(
            'Stopped %1$d waiting run in %2$s',
            'Stopped %1$d waiting runs in %2$s',
            count,
            'yaymatik-automation-for-woocommerce',
          ),
          count,
          named,
        );
  },
  get_orders: found(
    (count) =>
      count === 0
        ? __('Found no orders', 'yaymatik-automation-for-woocommerce')
        : sprintf(
            /* translators: %d: number of orders found */
            _n('Found %d order', 'Found %d orders', count, 'yaymatik-automation-for-woocommerce'),
            count,
          ),
    true,
  ),
  get_customers: found((count) =>
    count === 0
      ? __('Found no customers', 'yaymatik-automation-for-woocommerce')
      : sprintf(
          /* translators: %d: number of customers found */
          _n('Found %d customer', 'Found %d customers', count, 'yaymatik-automation-for-woocommerce'),
          count,
        ),
  ),
  get_products: found((count) =>
    count === 0
      ? __('Found no products', 'yaymatik-automation-for-woocommerce')
      : sprintf(
          /* translators: %d: number of products found */
          _n('Found %d product', 'Found %d products', count, 'yaymatik-automation-for-woocommerce'),
          count,
        ),
  ),
  get_coupons: found((count) =>
    count === 0
      ? __('Found no coupons', 'yaymatik-automation-for-woocommerce')
      : sprintf(
          /* translators: %d: number of coupons found */
          _n('Found %d coupon', 'Found %d coupons', count, 'yaymatik-automation-for-woocommerce'),
          count,
        ),
  ),
  set_variable: (step, run) => {
    const { value } = step.output;
    if (typeof value !== 'string' && typeof value !== 'number') return summary(step, run);
    /* translators: 1: variable name, 2: the value it was set to */
    return sprintf(__('%1$s = %2$s', 'yaymatik-automation-for-woocommerce'), text(step.input.name), cut(String(value)));
  },
};

const placeholderText = (value: unknown) =>
  Array.isArray(value) ? value.map(String).join(', ') : typeof value === 'number' ? String(value) : text(value);

/** Another plugin's `result` line: `{{ output.<key> }}` from the step's output, `{{ config.<field> }}` from its config. */
const catalogResult = (step: RunStepRow) => {
  const meta = step.stepType ? window.yayMatikMeta.automation.steps[step.stepType] : undefined;
  const line = meta?.result;
  if (!line) return null;
  // A config value reads as its option's label, as on the card.
  return fillTemplate(line, (name) => {
    const [, root, key] = /^(output|config)\.([a-z_][a-z0-9_]*)$/.exec(name) ?? [];
    if (root === 'output') {
      if (!Object.hasOwn(step.output, key)) return '';
      const output = meta.outputs.find((o) => o.key === key);
      const raw = placeholderText(step.output[key]);
      return output?.type === 'enum' ? optionLabel(output, raw) : raw;
    }
    if (root === 'config') return catalogLabel(step.stepType!, key, placeholderText(step.input[key]));
    return undefined;
  });
};

/** What a step did ("Yes", "Sent to a@b.com"), why it didn't, or else its card summary ("Set to Completed"). */
export function stepResult(step: RunStepRow, run: RunContext): string {
  if (step.held) return heldLine(step.held);
  // Waiting for its next try: the error that sent it here.
  if (step.nextTryAt) return step.error ?? '';
  if (step.status === 'skipped' || step.status === 'failed' || step.status === 'cancelled') return step.error ?? '';
  const mark = testMark(step);
  if (mark === 'effect' && isEmailStep(step)) {
    return sprintf(
      /* translators: %s: one or more email addresses, comma-separated */
      __('Would send to %s', 'yaymatik-automation-for-woocommerce'),
      placeholderText(step.output.to),
    );
  }
  // Not "resumed": a test run never waits.
  if (mark === 'wait') return summary(step, run);
  if (step.status !== 'running') {
    const result = step.stepType && results[step.stepType];
    if (result) return result(step, run);
    const own = step.stepType && steps[step.stepType]?.result;
    if (own) return own(step, run, summary(step, run));
    // A step whose only result is the path it took (Switch, A/B split).
    if (step.handleLabel && step.stepType && !steps[step.stepType]?.outputs(step.input).length) {
      /* translators: %s: name of the path a step took, e.g. "VIP" */
      return sprintf(__('Path: %s', 'yaymatik-automation-for-woocommerce'), step.handleLabel);
    }
    if (step.status === 'completed') {
      const line = catalogResult(step);
      if (line) return line;
    }
  }
  return summary(step, run);
}

/** "Reward expiry moved to 2027-03-30. This step waits until Mar 28, 2027 at 8:00 AM …": held, it spent no try. */
function heldLine(held: NonNullable<RunStepRow['held']>): string {
  return sprintf(
    /* translators: 1: what is due, e.g. "Reward expiry", 2: its new date, 3: day and time */
    __(
      '%1$s moved to %2$s. This step waits until %3$s so it doesn’t run early, then checks the date again.',
      'yaymatik-automation-for-woocommerce',
    ),
    held.label,
    held.date,
    held.until ? shortDayTime(held.until) : '',
  );
}

/** How a test run held a step back: `output['test-run']`, set on the server. */
const testMark = (step: RunStepRow) => step.output['test-run'];

const isEmailStep = (step: RunStepRow) =>
  step.stepType === 'send_email' ||
  step.stepType === 'send_internal_email' ||
  (!!step.stepType && !!window.yayMatikMeta.automation.steps[step.stepType]?.email);

/** "Not done — test run" or "Didn't wait — test run"; a loop's cap has its own line (the row's error). */
export function testNote(step: RunStepRow): string | undefined {
  const mark = testMark(step);
  if (mark === 'effect') return __('Not done — test run', 'yaymatik-automation-for-woocommerce');
  if (mark === 'wait') return __('Didn’t wait — test run', 'yaymatik-automation-for-woocommerce');
  return undefined;
}

/** "Tried 2 of 4 times. Next try at …": a step with Retries that was tried again, or waits for its next try. */
export function retryNote(step: RunStepRow): string | undefined {
  if (!step.retries || step.held || (step.attempt < 2 && !step.nextTryAt)) return undefined;
  const tried = sprintf(
    /* translators: 1: tries made, 2: tries allowed, e.g. "Tried 2 of 4 times." */
    __('Tried %1$d of %2$d times.', 'yaymatik-automation-for-woocommerce'),
    step.attempt,
    step.retries + 1,
  );
  if (!step.nextTryAt) return tried;
  /* translators: %s: day and time */
  return `${tried} ${sprintf(__('Next try at %s.', 'yaymatik-automation-for-woocommerce'), shortDayTime(step.nextTryAt))}`;
}
