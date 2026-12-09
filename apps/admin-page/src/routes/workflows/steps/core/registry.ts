import type { StepId, WorkflowNodeData, WorkflowNodeKind } from '@yaymatik/types';

import { inactiveSteps } from './inactiveStep';
import type { Step } from './types';

/**
 * Indexes steps by id. Throws on a duplicate id so a copy-pasted step folder fails fast.
 * `conditionStep` is the one step a Condition step uses; triggers and actions are picked.
 */
export function createRegistry(list: Step[], conditionStep: StepId) {
  const steps = {} as Record<StepId, Step>;
  for (const stepDef of list) {
    if (steps[stepDef.id]) throw new Error(`Duplicate step id "${stepDef.id}"`);
    steps[stepDef.id] = stepDef;
  }

  /** Data for a fresh step: triggers and actions start unchosen, a condition (Condition unless `block` names another) with its defaults. */
  function newNodeData(kind: WorkflowNodeKind, block: StepId = conditionStep): WorkflowNodeData {
    if (kind !== 'condition') return { block: null, config: {} };
    return { block, config: steps[block].defaults() };
  }

  /** The steps a new condition can be, Condition first. */
  const conditionSteps = list.filter((stepDef) => stepDef.kind === 'condition');

  /** Data after choosing a step for a trigger or action step: its defaults. Re-picking the same step keeps its settings. */
  function withStep(data: WorkflowNodeData, id: StepId): WorkflowNodeData {
    return data.block === id ? data : { ...data, block: id, config: steps[id].defaults() };
  }

  /** The step's step, or undefined while it isn't chosen. */
  const inactive = inactiveSteps();
  const stepOf = (data: WorkflowNodeData): Step | undefined =>
    data.block ? (steps[data.block] ?? inactive[data.block]) : undefined;

  return { steps, newNodeData, withStep, stepOf, conditionSteps };
}
