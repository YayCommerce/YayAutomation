import * as v from 'valibot';
import { __ } from '@wordpress/i18n';

import { schemaFromFields, visibleFields } from '@/routes/workflows/steps/core/fields/catalogSchema';
import { sealedShown } from '@/routes/workflows/steps/core/fields/widgets';
import type { Config } from '@/routes/workflows/steps/core/types';

export type ChatStepId =
  | 'send_slack_message'
  | 'send_discord_message'
  | 'send_google_chat_message'
  | 'send_telegram_message'
  | 'send_twilio_sms';

/** Its fields' checks, then PHP `SendChatMessage::validate()`'s own. */
export const schema = (id: ChatStepId) => {
  const catalog = window.yayMatikMeta.automation.steps[id]!;
  return v.pipe(
    schemaFromFields(catalog.fields, catalog.label),
    v.rawCheck(({ dataset, addIssue }) => {
      if (!dataset.typed || dataset.issues) return;
      const config = dataset.value as Config;
      // "Post with" an account hides it.
      if (!visibleFields(catalog.fields, config).some((field) => field.key === 'url')) return;
      const url = String(config.url ?? '');
      if (sealedShown(url) !== null) return;
      if (!/^https?:\/\/[^/?#{}\s]+(?:[/?#]|$)/i.test(url) || url.includes('{{')) {
        addIssue({
          message: __('Paste the whole webhook URL, starting with https://.', 'yaymatik-automation-for-woocommerce'),
          path: [{ type: 'object', origin: 'value', input: config, key: 'url', value: config.url }],
        });
      }
    }),
  ) as unknown as v.GenericSchema<Config>;
};
