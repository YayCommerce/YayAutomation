import * as v from 'valibot';
import { __, _n, sprintf } from '@wordpress/i18n';

/** Mirrors PHP `StopWaitingRuns::WORKFLOWS_MAX`. */
export const WORKFLOWS_MAX = 50;

export type StopWaitingRunsConfig = { workflows: number[] };

/** Mirrors PHP `StopWaitingRuns::sanitize()`: positive ids, once each, at most 50. */
export const workflowIds = (raw: unknown): number[] =>
  Array.isArray(raw)
    ? [
        ...new Set(
          raw
            .map((each) => (typeof each === 'number' || typeof each === 'string' ? Math.trunc(Number(each)) : 0))
            .filter((each) => Number.isFinite(each) && each > 0),
        ),
      ].slice(0, WORKFLOWS_MAX)
    : [];

export const normalize = (config: Record<string, unknown>): StopWaitingRunsConfig => ({
  workflows: workflowIds(config.workflows),
});

/** Mirrors PHP `StopWaitingRuns::validate()`. */
export const schema = v.pipe(
  v.record(v.string(), v.unknown()),
  v.rawCheck(({ dataset, addIssue }) => {
    if (!dataset.typed || workflowIds(dataset.value.workflows).length) return;
    addIssue({
      message: __('Stop waiting runs needs at least one workflow.', 'yaymatik-automation-for-woocommerce'),
      path: [
        { type: 'object', origin: 'value', input: dataset.value, key: 'workflows', value: dataset.value.workflows },
      ],
    });
  }),
) as unknown as v.GenericSchema<StopWaitingRunsConfig>;

/** "2 workflows": how many the step names. */
export const workflowsText = (count: number) =>
  sprintf(
    /* translators: %d: number of workflows */
    _n('%d workflow', '%d workflows', count, 'yaymatik-automation-for-woocommerce'),
    count,
  );
