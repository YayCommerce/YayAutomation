import { defineStep } from '@/routes/workflows/steps/core/defineStep';
import { WebhookReceivedForm } from './Form';
import { defaults, facts, normalize, schema, type WebhookReceivedConfig } from './schema';

/** Its fields from a test call are the trigger's facts: `trigger.<key>` in the steps below. */
export const webhookReceivedStep = () =>
  defineStep<WebhookReceivedConfig>({
    id: 'webhook_received',
    kind: 'trigger',
    schema,
    defaults,
    normalize,
    facts,
    Form: WebhookReceivedForm,
  });
