import { useState } from 'react';
import { useParams } from 'react-router';
import { __, sprintf } from '@wordpress/i18n';

import { LoadingButton } from '@/components/ui/button';
import { errorMessage } from '@/routes/workflows/api/workflow.api';
import { useEmailTools } from '@/routes/workflows/steps/core/fields/emailTools';
import { sealedShown } from '@/routes/workflows/steps/core/fields/widgets';
import type { Config } from '@/routes/workflows/steps/core/types';
import { TestResult } from '../send-http-request/Form';
import { sendHttpTest, type HttpTestResult } from '../send-http-request/http.api';

const ZAPIER_HELP = 'https://help.zapier.com/hc/en-us/articles/8496288690317-Trigger-Zaps-from-webhooks';
const MAKE_HELP = 'https://www.make.com/en/help/tools/webhooks';

/** "Zapier answered 200. …" by the host the test went to. */
function answered(url: string, status: number) {
  const host = (sealedShown(url) ?? url)
    .replace(/^https?:\/\//i, '')
    .replace(/[/?#].*$/s, '')
    .toLowerCase();
  if (host === 'zapier.com' || host.endsWith('.zapier.com')) {
    /* translators: %d: HTTP status, e.g. 200 */
    return sprintf(
      __('Zapier answered %d. Now map the fields in your Zap.', 'yaymatik-automation-for-woocommerce'),
      status,
    );
  }
  if (host === 'make.com' || host.endsWith('.make.com')) {
    return sprintf(
      /* translators: %d: HTTP status, e.g. 200 */
      __('Make answered %d. Now map the fields in your scenario.', 'yaymatik-automation-for-woocommerce'),
      status,
    );
  }
  /* translators: %d: HTTP status, e.g. 200 */
  return sprintf(__('The server answered %d.', 'yaymatik-automation-for-woocommerce'), status);
}

/** What it sends, where to find the URL, and Send test. */
export function ZapierFooter({ config }: { config: Config }) {
  const { workflowId = '' } = useParams();
  const tools = useEmailTools();
  const [test, setTest] = useState<{ result?: HttpTestResult; error?: string; running: boolean }>({ running: false });

  const sendTest = () => {
    if (!tools) return;
    setTest({ running: true });
    sendHttpTest(workflowId, tools.input())
      .then((result) => setTest({ result, running: false }))
      .catch((reason: unknown) => setTest({ error: errorMessage(reason), running: false }));
  };

  const result = test.result;
  return (
    <div className="flex flex-col gap-5">
      <p className="bg-muted m-0 min-w-0 truncate rounded-lg px-3 py-2.5 text-[13px]">
        <span className="text-muted-foreground">{__('Sends', 'yaymatik-automation-for-woocommerce')}</span>
        {'  '}
        {__('All data from the trigger, as JSON', 'yaymatik-automation-for-woocommerce')}
      </p>
      <div className="flex gap-3 text-[13px]">
        <a href={ZAPIER_HELP} target="_blank" rel="noreferrer" className="text-link hover:underline">
          {__('Where to find it in Zapier', 'yaymatik-automation-for-woocommerce')}
        </a>
        <a href={MAKE_HELP} target="_blank" rel="noreferrer" className="text-link hover:underline">
          {__('Where to find it in Make', 'yaymatik-automation-for-woocommerce')}
        </a>
      </div>
      <div className="flex flex-col gap-3 border-t pt-4">
        <LoadingButton
          size="sm"
          variant="outline"
          className="self-end"
          loading={test.running}
          disabled={!tools}
          onClick={sendTest}
        >
          {__('Send test', 'yaymatik-automation-for-woocommerce')}
        </LoadingButton>
        {test.error && <TestResult ok={false} title={test.error} />}
        {result &&
          (result.ok ? (
            <TestResult
              ok
              title={__('Sent', 'yaymatik-automation-for-woocommerce')}
              meta={answered(String(config.url ?? ''), result.status)}
            />
          ) : (
            <TestResult ok={false} title={result.message} body={result.body} />
          ))}
        {result?.ok && result.sample && (
          <p className="text-muted-foreground m-0 text-xs">
            {__(
              'Sent with made-up sample data: the store has nothing to use yet.',
              'yaymatik-automation-for-woocommerce',
            )}
          </p>
        )}
      </div>
    </div>
  );
}
