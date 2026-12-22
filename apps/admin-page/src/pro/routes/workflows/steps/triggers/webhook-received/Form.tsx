import { useEffect, useRef, useState } from 'react';
import { Copy, LoaderCircle, RefreshCw } from 'lucide-react';
import { useParams } from 'react-router';
import { __, sprintf } from '@wordpress/i18n';

import { shortDayTime } from '@/lib/helpers/date.helper';
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { InputGroup, InputGroupAddon, InputGroupButton, InputGroupInput } from '@/components/ui/input-group';
import { toast } from '@/components/ui/sonner';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { errorMessage } from '@/routes/workflows/api/workflow.api';
import { ConfigField } from '@/routes/workflows/steps/core/fields/ConfigField';
import { Notice } from '@/routes/workflows/steps/core/fields/widgets';
import type { StepFormProps } from '@/routes/workflows/steps/core/types';
import { copyText } from '../../../../integrations/copyText';
import {
  useHookQuery,
  useListenMutation,
  useRotateSecretMutation,
  type LearnedField,
} from '../../../../integrations/hooks.query';
import type { WebhookReceivedConfig } from './schema';

const typeLabels: Record<LearnedField['type'], string> = {
  text: __('Text', 'yaymatik-automation-for-woocommerce'),
  number: __('Number', 'yaymatik-automation-for-woocommerce'),
  boolean: __('Yes / no', 'yaymatik-automation-for-woocommerce'),
  email: __('Email', 'yaymatik-automation-for-woocommerce'),
};

const sameFields = (a: LearnedField[], b: LearnedField[]) => JSON.stringify(a) === JSON.stringify(b);

function CopyInput({ id, value }: { id: string; value: string }) {
  return (
    <InputGroup>
      <InputGroupInput id={id} readOnly value={value} className="font-mono text-xs" />
      <InputGroupAddon align="inline-end">
        <InputGroupButton
          size="icon-md"
          aria-label={__('Copy', 'yaymatik-automation-for-woocommerce')}
          onClick={() => copyText(value)}
        >
          <Copy />
        </InputGroupButton>
      </InputGroupAddon>
    </InputGroup>
  );
}

/** The workflow's incoming webhook URL and secret, and the fields of a test call. */
export function WebhookReceivedForm({ config, onChange }: StepFormProps<WebhookReceivedConfig>) {
  const { workflowId = '' } = useParams();
  const { data: hook, error } = useHookQuery(workflowId);
  const listen = useListenMutation(workflowId);
  const rotate = useRotateSecretMutation();
  const [fields, setFields] = useState(config.fields);
  const [confirmRotate, setConfirmRotate] = useState(false);

  // Read by the effect, not state: `onChange` re-renders at once, before this component's own update lands, and the effect would run again with the old fields.
  const applied = useRef(config.fields);

  // A test call's fields: they arrive while the panel polls, or came while it was closed.
  useEffect(() => {
    if (hook?.sample && !hook.listening && !sameFields(hook.sample, applied.current)) {
      applied.current = hook.sample;
      setFields(hook.sample);
      onChange({ fields: hook.sample });
    }
  }, [hook, onChange]);

  if (error) return <p className="text-destructive text-sm">{errorMessage(error)}</p>;
  if (!hook) {
    return (
      <p className="text-muted-foreground flex items-center gap-2 text-sm">
        <LoaderCircle className="size-4 animate-spin" aria-hidden />
        {__('Loading…', 'yaymatik-automation-for-woocommerce')}
      </p>
    );
  }

  const state = hook.listening ? 'waiting' : fields.length > 0 ? 'got' : 'idle';
  const toggleListen = (on: boolean) => listen.mutate(on, { onError: (reason) => toast.error(errorMessage(reason)) });

  return (
    <div className="flex flex-col gap-4">
      <ConfigField
        label={__('Incoming webhook URL', 'yaymatik-automation-for-woocommerce')}
        htmlFor="wh-url"
        errors={[]}
        description={__('POST JSON to it. Each workflow has its own URL.', 'yaymatik-automation-for-woocommerce')}
      >
        <CopyInput id="wh-url" value={hook.url} />
      </ConfigField>
      <ConfigField
        label={__('Secret', 'yaymatik-automation-for-woocommerce')}
        htmlFor="wh-secret"
        errors={[]}
        action={
          <Button
            variant="link"
            size="sm"
            className="h-auto gap-1 px-0 text-[12.5px]"
            onClick={() => setConfirmRotate(true)}
          >
            <RefreshCw className="size-3.5" aria-hidden /> {__('Make a new one', 'yaymatik-automation-for-woocommerce')}
          </Button>
        }
        description={
          hook.secret === ''
            ? __(
                'The secret can’t be read since the site moved. Make a new one and give it to the other service.',
                'yaymatik-automation-for-woocommerce',
              )
            : __(
                'Send it in the X-YayMatik-Secret header, or as ?secret= on the URL. Calls without it are refused.',
                'yaymatik-automation-for-woocommerce',
              )
        }
      >
        <CopyInput id="wh-secret" value={hook.secret} />
      </ConfigField>
      <div className="flex flex-col gap-3 rounded-lg border p-3">
        <div className="flex items-center justify-between gap-2">
          <span className="text-sm font-medium">
            {__('Fields from a test call', 'yaymatik-automation-for-woocommerce')}
          </span>
          {state === 'waiting' ? (
            <Button size="sm" variant="outline" disabled={listen.isPending} onClick={() => toggleListen(false)}>
              {__('Stop', 'yaymatik-automation-for-woocommerce')}
            </Button>
          ) : (
            <Button size="sm" variant="outline" disabled={listen.isPending} onClick={() => toggleListen(true)}>
              {state === 'got'
                ? __('Listen again', 'yaymatik-automation-for-woocommerce')
                : __('Listen for a test call', 'yaymatik-automation-for-woocommerce')}
            </Button>
          )}
        </div>
        {state === 'waiting' && (
          <p className="text-muted-foreground m-0 flex items-center gap-2 text-[13px]">
            <LoaderCircle className="size-4 animate-spin" aria-hidden />{' '}
            {__('Waiting for a test call… Send one from the other service now.', 'yaymatik-automation-for-woocommerce')}
          </p>
        )}
        {state === 'idle' && (
          <p className="text-muted-foreground m-0 text-[13px]">
            {__(
              'Send one call so later steps know which fields arrive. A new test call replaces them.',
              'yaymatik-automation-for-woocommerce',
            )}
          </p>
        )}
        {state === 'got' && (
          <>
            <p className="text-muted-foreground m-0 text-xs">
              {hook.sampledAt && hook.sample && sameFields(hook.sample, fields)
                ? sprintf(
                    /* translators: %s: date and time of the test call */
                    __('Received %s. Later steps can use these.', 'yaymatik-automation-for-woocommerce'),
                    shortDayTime(hook.sampledAt),
                  )
                : __('From an earlier test call. Later steps can use these.', 'yaymatik-automation-for-woocommerce')}
            </p>
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>{__('Field', 'yaymatik-automation-for-woocommerce')}</TableHead>
                  <TableHead>{__('Sample', 'yaymatik-automation-for-woocommerce')}</TableHead>
                  <TableHead>{__('Type', 'yaymatik-automation-for-woocommerce')}</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {fields.map((field) => (
                  <TableRow key={field.key}>
                    <TableCell className="font-mono text-xs">{field.key}</TableCell>
                    <TableCell className="text-muted-foreground max-w-32 truncate text-xs" title={field.sample}>
                      {field.sample}
                    </TableCell>
                    <TableCell>
                      <Badge variant="dimmed">{typeLabels[field.type]}</Badge>
                    </TableCell>
                  </TableRow>
                ))}
              </TableBody>
            </Table>
          </>
        )}
      </div>
      <Notice
        label={__('Limits:', 'yaymatik-automation-for-woocommerce')}
        text={__(
          ' 60 calls a minute. A repeated call with the same id field starts no second run.',
          'yaymatik-automation-for-woocommerce',
        )}
      />
      <AlertDialog open={confirmRotate} onOpenChange={setConfirmRotate}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{__('Make a new secret?', 'yaymatik-automation-for-woocommerce')}</AlertDialogTitle>
            <AlertDialogDescription>
              {__(
                'Calls with the old secret are refused from now on. Give the new one to the other service.',
                'yaymatik-automation-for-woocommerce',
              )}
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel>{__('Cancel', 'yaymatik-automation-for-woocommerce')}</AlertDialogCancel>
            <AlertDialogAction
              onClick={() => rotate.mutate(workflowId, { onError: (reason) => toast.error(errorMessage(reason)) })}
            >
              {__('Make a new one', 'yaymatik-automation-for-woocommerce')}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
    </div>
  );
}
