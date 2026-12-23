import { useState } from 'react';
import { useParams } from 'react-router';
import { __, sprintf } from '@wordpress/i18n';

import { LoadingButton } from '@/components/ui/button';
import { errorMessage } from '@/routes/workflows/api/workflow.api';
import { pathLabel } from '@/routes/workflows/steps/core/data';
import { useEmailTools } from '@/routes/workflows/steps/core/fields/emailTools';
import { useVariableScope } from '@/routes/workflows/steps/core/fields/variableScope';
import { parseTemplate } from '@/routes/workflows/steps/core/template';
import type { Config } from '@/routes/workflows/steps/core/types';
import { TestResult } from '../send-http-request/Form';
import { sendHttpTest, type HttpTestResult } from '../send-http-request/http.api';

/** The message as the channel will show it, each variable by its name. */
function MessagePreview({ message, where }: { message: string; where: string }) {
  const { fields } = useVariableScope();
  return (
    <div className="bg-card flex flex-col gap-3 rounded-xl border p-4 shadow-sm">
      <span className="text-muted-foreground text-[11px] font-semibold tracking-wider uppercase">
        {where
          ? sprintf(
              /* translators: %s: where the message goes, e.g. "#orders" or "Direct message" */
              __('Preview · %s', 'yaymatik-automation-for-woocommerce'),
              where,
            )
          : __('Preview', 'yaymatik-automation-for-woocommerce')}
      </span>
      <div className="flex gap-3">
        <span className="bg-primary text-primary-foreground flex size-8 shrink-0 items-center justify-center rounded-md text-xs font-semibold">
          Y
        </span>
        <div className="min-w-0">
          <span className="text-sm font-semibold">YayMatik</span>
          <p className="m-0 text-sm wrap-anywhere whitespace-pre-line">
            {message.trim() === ''
              ? __('Your message shows here.', 'yaymatik-automation-for-woocommerce')
              : parseTemplate(message).map((token, i) =>
                  token.type === 'text' ? (
                    token.text
                  ) : (
                    <span key={i} className="bg-muted rounded px-1 font-medium">
                      {(token.error === null && (fields.label(token.path) ?? pathLabel(token.path))) || token.raw}
                    </span>
                  ),
                )}
          </p>
        </div>
      </div>
    </div>
  );
}

/** A preview (with `where`), then Send test: one real message with sample data. */
export const chatFooter = (app: string, where?: (config: Config) => string) =>
  function ChatFooter({ config }: { config: Config }) {
    const { workflowId = '' } = useParams();
    const tools = useEmailTools();
    const [test, setTest] = useState<{ result?: HttpTestResult; error?: string; running: boolean }>({
      running: false,
    });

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
        {where && <MessagePreview message={String(config.message ?? '')} where={where(config)} />}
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
                meta={sprintf(
                  /* translators: 1: chat app, e.g. Slack, 2: HTTP status, e.g. 200 */
                  __('%1$s answered %2$d.', 'yaymatik-automation-for-woocommerce'),
                  app,
                  result.status,
                )}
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
  };
