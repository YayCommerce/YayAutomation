import { steps as editionSteps } from '@edition/steps';
import type { StepId, WorkflowNodeData } from '@yaymatik/types';

import { addCustomerTagStep } from './actions/add-customer-tag';
import { addOrderNoteStep } from './actions/add-order-note';
import { addOrderTagStep } from './actions/add-order-tag';
import { callWorkflowStep } from './actions/call-workflow';
import { changeOrderStatusStep } from './actions/change-order-status';
import { findCouponStep } from './actions/find-coupon';
import { forEachStep } from './actions/for-each';
import { generateCouponStep } from './actions/generate-coupon';
import { getCouponsStep, getCustomersStep, getOrdersStep, getProductsStep } from './actions/get-data';
import { removeCustomerTagStep } from './actions/remove-customer-tag';
import { removeOrderTagStep } from './actions/remove-order-tag';
import { sendEmailStep } from './actions/send-email';
import { EmailActions } from './actions/send-email/EmailActions';
import { sendInternalEmailStep } from './actions/send-internal-email';
import { setVariableStep } from './actions/set-variable';
import { stopStep } from './actions/stop';
import { stopWaitingRunsStep } from './actions/stop-waiting-runs';
import { unsubscribeCustomerStep } from './actions/unsubscribe-customer';
import { waitStep } from './actions/wait';
import { criteriaStep } from './conditions/criteria';
import { switchStep } from './conditions/switch';
import { defineStep } from './core/defineStep';
import { editorFooter } from './core/fields/EditorFrame';
import { createRegistry } from './core/registry';
import { calledByStep } from './triggers/called-by';
import { cartAbandonedStep } from './triggers/cart-abandoned';
import { checkoutAbandonedStep } from './triggers/checkout-abandoned';
import { customerAccountCreatedStep } from './triggers/customer-account-created';
import { customerTagAddedStep } from './triggers/customer-tag-added';
import { intervalStep } from './triggers/interval';
import { manualStep } from './triggers/manual';
import { orderCreatedStep } from './triggers/order-created';
import { orderNoteAddedStep } from './triggers/order-note-added';
import { orderPaidStep } from './triggers/order-paid';
import { orderRefundedStep } from './triggers/order-refunded';
import { orderStatusChangedStep } from './triggers/order-status-changed';
import { productBackInStockStep } from './triggers/product-back-in-stock';
import { productLowStockStep } from './triggers/product-low-stock';
import { productOutOfStockStep } from './triggers/product-out-of-stock';
import { reviewPostedStep } from './triggers/review-posted';
import { runFailedStep } from './triggers/run-failed';

export type { Step } from './core/types';
export { plainSummary, SummaryText } from './core/defineStep';

const coreSteps = [
  intervalStep,
  calledByStep,
  manualStep,
  orderCreatedStep,
  orderStatusChangedStep,
  orderPaidStep,
  orderRefundedStep,
  orderNoteAddedStep,
  cartAbandonedStep,
  checkoutAbandonedStep,
  customerAccountCreatedStep,
  customerTagAddedStep,
  reviewPostedStep,
  productLowStockStep,
  productOutOfStockStep,
  productBackInStockStep,
  runFailedStep,
  criteriaStep,
  switchStep,
  sendEmailStep,
  sendInternalEmailStep,
  changeOrderStatusStep,
  addOrderNoteStep,
  addOrderTagStep,
  removeOrderTagStep,
  addCustomerTagStep,
  removeCustomerTagStep,
  unsubscribeCustomerStep,
  generateCouponStep,
  findCouponStep,
  getOrdersStep,
  getCustomersStep,
  getProductsStep,
  getCouponsStep,
  waitStep,
  setVariableStep,
  stopStep,
  forEachStep,
  callWorkflowStep,
  stopWaitingRunsStep,
  ...editionSteps,
];

/** Another plugin's steps, from the catalog: an email action gets Preview / Send test, an `editor` its button. */
const coreIds = new Set<string>(coreSteps.map((stepDef) => stepDef.id));
const moduleSteps = Object.entries(window.yayMatikMeta.automation.steps)
  .filter(([id, meta]) => !coreIds.has(id) && (meta?.kind === 'trigger' || meta?.kind === 'action'))
  .map(([id, meta]) =>
    defineStep({
      id: id as StepId,
      kind: meta!.kind,
      ...(meta?.email ? { Actions: EmailActions } : {}),
      ...(meta?.editor ? { Footer: editorFooter(id, meta.editor, meta.label) } : {}),
    }),
  );

/**
 * Every step the editor knows. To add a core one: create its folder under triggers/, conditions/ or
 * actions/ (named after the step id in kebab-case), add its PHP class, and list it here; a Pro one goes in
 * `src/pro/` and its list.
 */
export const { steps, newNodeData, withStep, stepOf, conditionSteps } = createRegistry(
  [...coreSteps, ...moduleSteps],
  'condition',
);

/** A step's outputs for its settings, for `availableVariables()`; none from a step whose plugin is off, as in PHP. */
export const outputsOf = (data: WorkflowNodeData) => {
  const stepDef = stepOf(data);
  return stepDef && !stepDef.inactive ? stepDef.outputs(data.config) : [];
};

/** A trigger's facts that its settings define (Called by workflow's inputs), for `availableVariables()` and `fieldsAt()`; null for the others. */
export const factsOf = (data: WorkflowNodeData) => {
  const stepDef = stepOf(data);
  return stepDef && !stepDef.inactive ? stepDef.facts(data.config) : null;
};

/** The item type of a For each's list, for `availableVariables()` and `fieldsAt()`; null for other steps. */
export const loopItemOf = (data: WorkflowNodeData) => stepOf(data)?.loopItem(data.config) ?? null;
