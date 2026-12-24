import { defineStep, value } from '@/routes/workflows/steps/core/defineStep';
import { variableNames } from '@/routes/workflows/steps/core/summary';
import { SendHttpRequestForm } from './Form';
import { httpDetail, HttpRunDetail } from './RunDetail';
import { normalize, outputs, schema, shortUrl, STEP_ID, type SendHttpRequestConfig } from './schema';

/** Its outputs are `status` and the response fields Send test learned (`body_<key>`). */
export const sendHttpRequestStep = () =>
  defineStep<SendHttpRequestConfig>({
    id: STEP_ID,
    kind: 'action',
    schema: schema(),
    normalize,
    outputs,
    summaryValues: { url: (config, at) => value(variableNames(shortUrl(config.url), at)) },
    Form: SendHttpRequestForm,
    result: (step, _run, summary) => httpDetail(step)?.line ?? summary,
    Detail: HttpRunDetail,
  });
