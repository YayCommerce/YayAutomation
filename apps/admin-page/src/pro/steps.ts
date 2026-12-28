import type { Step } from '@/routes/workflows/steps/core/types';
import { addBrevoContactStep } from './routes/workflows/steps/actions/brevo';
import { changeCustomerRoleStep } from './routes/workflows/steps/actions/change-customer-role';
import {
  sendDiscordMessageStep,
  sendGoogleChatMessageStep,
  sendSlackMessageStep,
  sendTelegramMessageStep,
} from './routes/workflows/steps/actions/chat-message';
import { addMailchimpContactStep, addMailchimpTagsStep } from './routes/workflows/steps/actions/mailchimp';
import { resendWcEmailStep } from './routes/workflows/steps/actions/resend-wc-email';
import { sendHttpRequestStep } from './routes/workflows/steps/actions/send-http-request';
import { sendToZapierMakeStep } from './routes/workflows/steps/actions/send-to-zapier-make';
import { sendTwilioSmsStep } from './routes/workflows/steps/actions/twilio-sms';
import { updateCustomerMetaStep } from './routes/workflows/steps/actions/update-customer-meta';
import { updateOrderMetaStep } from './routes/workflows/steps/actions/update-order-meta';
import { waitUntilStep } from './routes/workflows/steps/actions/wait-until';
import { abSplitStep } from './routes/workflows/steps/conditions/ab-split';
import { customerInactiveStep } from './routes/workflows/steps/triggers/customer-inactive';
import { customerLoggedInStep } from './routes/workflows/steps/triggers/customer-logged-in';
import { customerOrderCountReachesStep } from './routes/workflows/steps/triggers/customer-order-count-reaches';
import { customerTotalSpendReachesStep } from './routes/workflows/steps/triggers/customer-total-spend-reaches';
import { userLoggedInStep } from './routes/workflows/steps/triggers/user-logged-in';
import { webhookReceivedStep } from './routes/workflows/steps/triggers/webhook-received';

/** Pro's steps, added to core's. Built only with a license: without one PHP's catalog has none of them. */
export const steps: Step[] = window.yayMatikPro.licensed
  ? [
      customerInactiveStep(),
      customerOrderCountReachesStep(),
      customerTotalSpendReachesStep(),
      userLoggedInStep(),
      customerLoggedInStep(),
      webhookReceivedStep(),
      resendWcEmailStep(),
      updateOrderMetaStep(),
      updateCustomerMetaStep(),
      changeCustomerRoleStep(),
      sendHttpRequestStep(),
      sendToZapierMakeStep(),
      sendSlackMessageStep(),
      sendDiscordMessageStep(),
      sendGoogleChatMessageStep(),
      sendTelegramMessageStep(),
      sendTwilioSmsStep(),
      addMailchimpContactStep(),
      addMailchimpTagsStep(),
      addBrevoContactStep(),
      waitUntilStep(),
      abSplitStep(),
    ]
  : [];
