import * as v from 'valibot';
import { __ } from '@wordpress/i18n';

import { defineStep } from '@/routes/workflows/steps/core/defineStep';
import { schemaFromFields } from '@/routes/workflows/steps/core/fields/catalogSchema';
import { sealedShown } from '@/routes/workflows/steps/core/fields/widgets';
import type { Config } from '@/routes/workflows/steps/core/types';
import { httpDetail, HttpRunDetail } from '../send-http-request/RunDetail';
import { ZapierFooter } from './Footer';

const STEP_ID = 'send_to_zapier_make';

const catalog = () => window.yayMatikMeta.automation.steps[STEP_ID]!;

/** Its fields' checks, then PHP `SendToZapierMake::validate()`'s own. */
const schema = () =>
  v.pipe(
    schemaFromFields(catalog().fields, catalog().label),
    v.rawCheck(({ dataset, addIssue }) => {
      if (!dataset.typed || dataset.issues) return;
      const config = dataset.value as Config;
      const url = String(config.url ?? '');
      if (sealedShown(url) !== null) return;
      if (!/^https?:\/\/[^/?#{}\s]+(?:[/?#]|$)/i.test(url) || url.includes('{{')) {
        addIssue({
          message: __(
            'Paste the whole Destination URL, starting with https://.',
            'yaymatik-automation-for-woocommerce',
          ),
          path: [{ type: 'object', origin: 'value', input: config, key: 'url', value: config.url }],
        });
      }
    }),
  ) as unknown as v.GenericSchema<Config>;

/** Send HTTP request with only the Destination URL to set; its run history is the same. */
export const sendToZapierMakeStep = () =>
  defineStep({
    id: STEP_ID,
    kind: 'action',
    schema: schema(),
    Footer: ZapierFooter,
    result: (step, _run, summary) => httpDetail(step)?.line ?? summary,
    Detail: HttpRunDetail,
  });
