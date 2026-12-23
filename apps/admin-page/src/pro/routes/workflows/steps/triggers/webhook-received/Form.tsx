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
        label={__('Webhook URL', 'yaymatik-automation-for-woocommerce')}
        htmlFor="wh-url"
        errors={[]}
        tip={__(
          'A web address other apps call to send data to your store. They send it as JSON, by POST.',
          'yaymatik-automation-for-woocommerce',
        )}
        description={__(
          'Paste it into the other app. Each workflow has its own.',
          'yaymatik-automation-for-woocommerce',
        )}
      >
        <CopyInput id="wh-url" value={hook.url} />
      </ConfigField>
      <ConfigField
        label={__('Secret', 'yaymatik-automation-for-woocommerce')}
        htmlFor="wh-secret"
        errors={[]}
        tip={__(
          'Send it in the X-YayMatik-Secret header, or add ?secret= to the URL. Calls without it are refused.',
          'yaymatik-automation-for-woocommerce',
        )}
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
                'This site moved to a new address, so the secret stopped working. Make a new one and add it in the other app.',
                'yaymatik-automation-for-woocommerce',
              )
            : __('Add it in the other app, so only it can start this workflow.', 'yaymatik-automation-for-woocommerce')
        }
      >
        <CopyInput id="wh-secret" value={hook.secret} />
      </ConfigField>
      <div className="flex flex-col gap-3 rounded-lg border p-3">
        <div className="flex items-center justify-between gap-2">
          <span className="text-sm font-medium">{__('Sample data', 'yaymatik-automation-for-woocommerce')}</span>
          {state === 'waiting' ? (
            <Button size="sm" variant="outline" disabled={listen.isPending} onClick={() => toggleListen(false)}>
              {__('Stop', 'yaymatik-automation-for-woocommerce')}
            </Button>
          ) : (
            <Button size="sm" variant="outline" disabled={listen.isPending} onClick={() => toggleListen(true)}>
              {state === 'got'
                ? __('Wait for another test', 'yaymatik-automation-for-woocommerce')
                : __('Wait for a test', 'yaymatik-automation-for-woocommerce')}
            </Button>
          )}
        </div>
        {state === 'waiting' && (
          <p className="text-muted-foreground m-0 flex items-center gap-2 text-[13px]">
            <LoaderCircle className="size-4 animate-spin" aria-hidden />{' '}
            {__('Waiting… Send a test from the other app now.', 'yaymatik-automation-for-woocommerce')}
          </p>
        )}
        {state === 'idle' && (
          <p className="text-muted-foreground m-0 text-[13px]">
            {__(
              'Send a test from the other app, so later steps can use its data.',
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
                    __('Received %s. Later steps can use this data.', 'yaymatik-automation-for-woocommerce'),
                    shortDayTime(hook.sampledAt),
                  )
                : __('From an earlier test. Later steps can use this data.', 'yaymatik-automation-for-woocommerce')}
            </p>
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>{__('Name', 'yaymatik-automation-for-woocommerce')}</TableHead>
                  <TableHead>{__('Example', 'yaymatik-automation-for-woocommerce')}</TableHead>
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
          ' 60 calls a minute. A repeat call with the same id doesn’t start a second run.',
          'yaymatik-automation-for-woocommerce',
        )}
      />
      <AlertDialog open={confirmRotate} onOpenChange={setConfirmRotate}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{__('Make a new secret?', 'yaymatik-automation-for-woocommerce')}</AlertDialogTitle>
            <AlertDialogDescription>
              {__(
                'The old secret stops working now. Add the new one in the other app.',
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
