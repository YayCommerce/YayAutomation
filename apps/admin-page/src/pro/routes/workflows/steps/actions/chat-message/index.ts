import * as v from 'valibot';
import { __ } from '@wordpress/i18n';

import { defineStep } from '@/routes/workflows/steps/core/defineStep';
import { schemaFromFields } from '@/routes/workflows/steps/core/fields/catalogSchema';
import type { Config } from '@/routes/workflows/steps/core/types';
import { httpDetail, HttpRunDetail } from '../send-http-request/RunDetail';
import { chatFooter } from './Footer';

type ChatStepId = 'send_slack_message' | 'send_discord_message' | 'send_google_chat_message';

/** Its fields' checks, then PHP `SendChatMessage::validate()`'s own. */
const schema = (id: ChatStepId) => {
  const catalog = window.yayMatikMeta.automation.steps[id]!;
  return v.pipe(
    schemaFromFields(catalog.fields, catalog.label),
    v.rawCheck(({ dataset, addIssue }) => {
      if (!dataset.typed || dataset.issues) return;
      const config = dataset.value as Config;
      const url = String(config.url ?? '');
      if (!/^https?:\/\/[^/?#{}\s]+(?:[/?#]|$)/i.test(url) || url.includes('{{')) {
        addIssue({
          message: __('Paste the whole webhook URL, starting with https://.', 'yaymatik-automation-for-woocommerce'),
          path: [{ type: 'object', origin: 'value', input: config, key: 'url', value: config.url }],
        });
      }
    }),
  ) as unknown as v.GenericSchema<Config>;
};

/** One chat app's step: webhook URL and message drawn from the catalog, Send test, and run history as Send HTTP request's. */
const chatStep = (id: ChatStepId, app: string, preview: boolean) =>
  defineStep({
    id,
    kind: 'action',
    schema: schema(id),
    Footer: chatFooter(app, preview),
    result: (step, _run, summary) => httpDetail(step)?.line ?? summary,
    Detail: HttpRunDetail,
  });

export const sendSlackMessageStep = () => chatStep('send_slack_message', 'Slack', true);
export const sendDiscordMessageStep = () => chatStep('send_discord_message', 'Discord', false);
export const sendGoogleChatMessageStep = () => chatStep('send_google_chat_message', 'Google Chat', false);
