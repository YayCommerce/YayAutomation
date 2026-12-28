import { useState } from 'react';
import { useParams } from 'react-router';
import { __, sprintf } from '@wordpress/i18n';

import { LoadingButton } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { errorMessage } from '@/routes/workflows/api/workflow.api';
import { useEmailTools } from '@/routes/workflows/steps/core/fields/emailTools';
import { TestResult } from '../send-http-request/Form';
import { sendHttpTest, type HttpTestResult } from '../send-http-request/http.api';

/** Send test to a number the owner types: the step's own To would text a customer picked as sample data. */
export function SmsFooter() {
  const { workflowId = '' } = useParams();
  const tools = useEmailTools();
  const [phone, setPhone] = useState('');
  const [test, setTest] = useState<{ result?: HttpTestResult; error?: string; running: boolean }>({
    running: false,
  });

  const sendTest = () => {
    if (!tools) return;
    setTest({ running: true });
    const input = tools.input();
    sendHttpTest(workflowId, { ...input, config: { ...input.config, to: phone.trim() } })
      .then((result) => setTest({ result, running: false }))
      .catch((reason: unknown) => setTest({ error: errorMessage(reason), running: false }));
  };

  const result = test.result;
  return (
    <div className="flex flex-col gap-3 border-t pt-4">
      <div className="flex items-center gap-2">
        <Input
          type="tel"
          value={phone}
          onChange={(event) => setPhone(event.target.value)}
          placeholder="+14155550123"
          aria-label={__('Phone number for the test', 'yaymatik-automation-for-woocommerce')}
        />
        <LoadingButton
          size="sm"
          variant="outline"
          loading={test.running}
          disabled={!tools || !phone.trim().startsWith('+')}
          onClick={sendTest}
        >
          {__('Send test', 'yaymatik-automation-for-woocommerce')}
        </LoadingButton>
      </div>
      <p className="text-muted-foreground m-0 text-xs">
        {__(
          'The test texts this number, in international format with +, and fills the message with sample data.',
          'yaymatik-automation-for-woocommerce',
        )}
      </p>
      {test.error && <TestResult ok={false} title={test.error} />}
      {result &&
        (result.ok ? (
          <TestResult
            ok
            title={__('Sent', 'yaymatik-automation-for-woocommerce')}
            meta={sprintf(
              /* translators: %d: HTTP status, e.g. 201 */
              __('Twilio answered %d.', 'yaymatik-automation-for-woocommerce'),
              result.status,
            )}
          />
        ) : (
          <TestResult ok={false} title={result.message} body={result.body} />
        ))}
    </div>
  );
}
