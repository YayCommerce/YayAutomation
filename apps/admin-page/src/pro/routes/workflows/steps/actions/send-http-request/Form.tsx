import { useRef, useState } from 'react';
import { ChevronDown, CircleCheck, CircleX, Plus, Trash2 } from 'lucide-react';
import { useParams } from 'react-router';
import type * as v from 'valibot';
import { __, sprintf } from '@wordpress/i18n';

import { Badge } from '@/components/ui/badge';
import { Button, LoadingButton } from '@/components/ui/button';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import { Input } from '@/components/ui/input';
import { HelpTip } from '@/components/ui/tooltip';
import { errorMessage } from '@/routes/workflows/api/workflow.api';
import { useEmailTools } from '@/routes/workflows/steps/core/fields/emailTools';
import { StepForm } from '@/routes/workflows/steps/core/fields/StepForm';
import type { Config, StepFormProps } from '@/routes/workflows/steps/core/types';
import { sendHttpTest, type HttpTestResult } from './http.api';
import { FIELD_PREFIX, headerNameValid, schema, STEP_ID, type HttpHeader, type SendHttpRequestConfig } from './schema';

/** Drawn by this form, not by `StepForm`. */
const OWN_KEYS = ['headers', 'fields'];

function Headers({ rows, onChange }: { rows: HttpHeader[]; onChange: (rows: HttpHeader[]) => void }) {
  const invalid = rows.some((row) => (row.name || row.value) && !headerNameValid(row.name.trim()));
  const set = (index: number, key: keyof HttpHeader, value: string) =>
    onChange(rows.map((row, i) => (i === index ? { ...row, [key]: value } : row)));
  return (
    <div className="flex flex-col gap-2">
      <span className="flex items-center gap-1.5 text-sm font-medium">
        {__('Headers', 'yaymatik-automation-for-woocommerce')}
        <HelpTip
          content={__(
            'Extra details sent with the request, such as an API version. The service’s API docs say which it needs.',
            'yaymatik-automation-for-woocommerce',
          )}
        />
      </span>
      {rows.map((row, index) => (
        <div key={index} className="flex gap-2">
          <Input
            value={row.name}
            placeholder={__('Name', 'yaymatik-automation-for-woocommerce')}
            aria-label={__('Header name', 'yaymatik-automation-for-woocommerce')}
            onChange={(event) => set(index, 'name', event.target.value)}
          />
          <Input
            value={row.value}
            placeholder={__('Value', 'yaymatik-automation-for-woocommerce')}
            aria-label={__('Header value', 'yaymatik-automation-for-woocommerce')}
            onChange={(event) => set(index, 'value', event.target.value)}
          />
          <Button
            variant="ghost"
            size="icon"
            aria-label={__('Remove header', 'yaymatik-automation-for-woocommerce')}
            onClick={() => onChange(rows.filter((_, i) => i !== index))}
          >
            <Trash2 />
          </Button>
        </div>
      ))}
      {invalid && (
        <p className="text-destructive m-0 text-[13px]">
          {__('Enter header names with no spaces, for example X-Source.', 'yaymatik-automation-for-woocommerce')}
        </p>
      )}
      <Button
        variant="outline"
        size="sm"
        className="self-start"
        onClick={() => onChange([...rows, { name: '', value: '' }])}
      >
        <Plus aria-hidden /> {__('Add header', 'yaymatik-automation-for-woocommerce')}
      </Button>
    </div>
  );
}

/** A test call's result: ok or failed line, then a monospace body. */
export function TestResult({ ok, title, meta, body }: { ok: boolean; title: string; meta?: string; body?: string }) {
  return (
    <div className="flex flex-col gap-2 rounded-lg border p-3">
      <div className="flex items-center gap-2 text-[13px]">
        {ok ? (
          <CircleCheck className="text-success size-4 shrink-0" aria-hidden />
        ) : (
          <CircleX className="text-destructive size-4 shrink-0" aria-hidden />
        )}
        <span className="font-medium">{title}</span>
        {meta && <span className="text-muted-foreground">{meta}</span>}
      </div>
      {body && (
        <pre className="bg-muted text-muted-foreground-600 m-0 max-h-56 overflow-auto rounded-md px-3 py-2 font-mono text-xs/5 wrap-anywhere whitespace-pre-wrap">
          {body}
        </pre>
      )}
    </div>
  );
}

function Outputs({ keys }: { keys: string[] }) {
  return (
    <div className="flex flex-wrap items-center gap-1.5">
      <span className="text-muted-foreground text-xs">
        {__('Later steps can use', 'yaymatik-automation-for-woocommerce')}
      </span>
      {keys.map((key) => (
        <Badge key={key} variant="dimmed" className="font-mono">
          {key}
        </Badge>
      ))}
    </div>
  );
}

/** Method, URL, connection and body drawn from the catalog; headers under More options; Send test learns the response's fields. */
export function SendHttpRequestForm({ config, onChange }: StepFormProps<SendHttpRequestConfig>) {
  const { workflowId = '' } = useParams();
  const tools = useEmailTools();
  const fields = window.yayMatikMeta.automation.steps[STEP_ID]!.fields;
  const drawn = fields.filter((field) => !OWN_KEYS.includes(field.key));
  const [checks] = useState(() => schema() as unknown as v.GenericSchema<Config>);
  const [headers, setHeaders] = useState(config.headers);
  const [learned, setLearned] = useState(config.fields);
  const [test, setTest] = useState<{ result?: HttpTestResult; error?: string; running: boolean }>({ running: false });
  // The whole config as last sent: each part changes on its own, and `onChange` takes all of it.
  const latest = useRef(config);
  const change = (next: Partial<SendHttpRequestConfig>) => {
    latest.current = { ...latest.current, ...next };
    onChange(latest.current);
  };

  const sendTest = () => {
    if (!tools) return;
    setTest({ running: true });
    sendHttpTest(workflowId, tools.input())
      .then((result) => {
        setTest({ result, running: false });
        // An answer with no fields (204, a list) keeps the ones learned before: later steps may use them.
        if (result.ok && result.fields.length > 0) {
          setLearned(result.fields);
          change({ fields: result.fields });
        }
      })
      .catch((reason: unknown) => setTest({ error: errorMessage(reason), running: false }));
  };

  const result = test.result;
  return (
    <div className="flex flex-col gap-5">
      <StepForm
        fields={drawn}
        schema={checks}
        config={config}
        onChange={(values) =>
          change(Object.fromEntries(drawn.map((field) => [field.key, values[field.key]])) as SendHttpRequestConfig)
        }
      />
      <Collapsible defaultOpen={headers.length > 0}>
        <CollapsibleTrigger className="group text-muted-foreground-600 flex items-center gap-1 text-[13px] font-medium">
          <ChevronDown className="size-3.5 transition-transform group-data-[state=closed]:-rotate-90" aria-hidden />
          {__('More options', 'yaymatik-automation-for-woocommerce')}
        </CollapsibleTrigger>
        <CollapsibleContent className="flex flex-col gap-5 pt-3">
          <Headers
            rows={headers}
            onChange={(rows) => {
              setHeaders(rows);
              change({ headers: rows });
            }}
          />
        </CollapsibleContent>
      </Collapsible>
      <div className="flex flex-col gap-3 border-t pt-4">
        <div className="flex items-center justify-between gap-2">
          <span className="text-muted-foreground text-[13px]">
            {__('Sends one real request with sample data.', 'yaymatik-automation-for-woocommerce')}
          </span>
          <LoadingButton size="sm" variant="outline" loading={test.running} disabled={!tools} onClick={sendTest}>
            {__('Send test', 'yaymatik-automation-for-woocommerce')}
          </LoadingButton>
        </div>
        {test.error && <TestResult ok={false} title={test.error} />}
        {result && (
          <TestResult
            ok={result.ok}
            title={result.status ? `${result.status} ${result.reason}`.trim() : result.message}
            meta={
              result.status
                ? /* translators: %d: milliseconds */ sprintf(
                    __('in %d ms', 'yaymatik-automation-for-woocommerce'),
                    result.ms,
                  )
                : undefined
            }
            body={result.body}
          />
        )}
        {result?.ok && result.sample && (
          <p className="text-muted-foreground m-0 text-xs">
            {__(
              'Sent with made-up sample data: the store has nothing to use yet.',
              'yaymatik-automation-for-woocommerce',
            )}
          </p>
        )}
        {(result?.ok || learned.length > 0) && (
          <Outputs keys={['status', ...learned.map((field) => `${FIELD_PREFIX}${field.key}`)]} />
        )}
      </div>
    </div>
  );
}
