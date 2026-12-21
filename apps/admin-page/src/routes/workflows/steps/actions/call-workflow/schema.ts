import * as v from 'valibot';
import { __ } from '@wordpress/i18n';

export type CallWorkflowConfig = { workflow: string; inputs: Record<string, string> };

export const defaults = (): CallWorkflowConfig => ({ workflow: '', inputs: {} });

const KEY = /^[a-z][a-z0-9_]*$/;
const MAX = 10;

/** Mirrors PHP `CallWorkflow::sanitize()`: well-formed keys, one line each. */
export function normalize(config: Record<string, unknown>): CallWorkflowConfig {
  const given =
    config.inputs && typeof config.inputs === 'object' && !Array.isArray(config.inputs) ? config.inputs : {};
  const inputs: Record<string, string> = {};
  for (const [key, value] of Object.entries(given).slice(0, MAX)) {
    if (KEY.test(key) && (typeof value === 'string' || typeof value === 'number')) {
      inputs[key] = String(value).replace(/\s+/g, ' ').trim();
    }
  }
  const workflow = config.workflow;
  return {
    workflow: typeof workflow === 'string' || typeof workflow === 'number' ? String(workflow).trim() : '',
    inputs,
  };
}

/** Mirrors PHP `CallWorkflow::validate()`. */
export const schema = v.pipe(
  v.record(v.string(), v.unknown()),
  v.rawCheck(({ dataset, addIssue }) => {
    if (!dataset.typed) return;
    const { workflow } = normalize(dataset.value);
    if (/^[1-9]\d*$/.test(workflow)) return;
    addIssue({
      message:
        workflow === ''
          ? __('Call workflow needs a workflow.', 'yaymatik-automation-for-woocommerce')
          : __('Choose a workflow.', 'yaymatik-automation-for-woocommerce'),
      path: [{ type: 'object', origin: 'value', input: dataset.value, key: 'workflow', value: workflow }],
    });
  }),
) as unknown as v.GenericSchema<CallWorkflowConfig>;
