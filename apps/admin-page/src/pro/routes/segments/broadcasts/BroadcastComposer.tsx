import { useMemo, useState, type ReactNode } from 'react';
import type { EmailPreview, WorkflowGraph } from '@yaymatik/types';
import { format } from 'date-fns';
import { ChevronLeft, Eye, Info, Palette, Send } from 'lucide-react';
import { useNavigate } from 'react-router';
import { __, _n, sprintf } from '@wordpress/i18n';

import { formatDate, shortDayTime, storeZone } from '@/lib/helpers/date.helper';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button, LoadingButton } from '@/components/ui/button';
import { DatePicker } from '@/components/ui/date-picker';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Field, FieldDescription, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { toast } from '@/components/ui/sonner';
import { TimeInput } from '@/components/ui/time-input';
import { errorMessage } from '@/routes/workflows/api/workflow.api';
import { ConfirmDialog } from '@/routes/workflows/shared/actions/WorkflowActions';
import { factsOf, loopItemOf, outputsOf } from '@/routes/workflows/steps';
import { PreviewDialog } from '@/routes/workflows/steps/actions/send-email/PreviewDialog';
import { RichTextEditor } from '@/routes/workflows/steps/core/fields/RichTextEditor';
import { VariableScopeContext, type VariableScope } from '@/routes/workflows/steps/core/fields/variableScope';
import { availableLists, availableVariables, fieldsAt } from '@/routes/workflows/steps/core/variables';
import { useSegmentsQuery } from '../segments.query';
import { SlowNote } from '../SlowNote';
import {
  previewBroadcast,
  sendTestBroadcast,
  useAudienceQuery,
  useSaveBroadcastMutation,
  useSendBroadcastMutation,
  type Broadcast,
  type BroadcastChanges,
  type BroadcastEmail,
} from './broadcasts.query';

const n = (value: number) => new Intl.NumberFormat().format(value);
const YAYSMTP_URL = 'https://wordpress.org/plugins/yaysmtp/';

/**
 * PHP `Broadcasts::graph()`'s shape, for the variables the email can use: each customer of the segment.
 * No trigger, so the Manual trigger's facts aren't offered.
 */
const GRAPH: WorkflowGraph = {
  nodes: [
    { id: 'trigger', kind: 'trigger', position: { x: 0, y: 0 }, data: { block: null, config: {} } },
    { id: 'get', kind: 'action', position: { x: 0, y: 170 }, data: { block: 'get_customers', config: {} } },
    {
      id: 'loop',
      kind: 'action',
      position: { x: 0, y: 340 },
      data: { block: 'for_each', config: { source: 'steps.get.customers' } },
    },
    {
      id: 'email',
      kind: 'action',
      parentId: 'loop',
      position: { x: -200, y: 510 },
      data: { block: 'send_email', config: {} },
    },
  ],
  edges: [
    { id: 'trigger-get', source: 'trigger', target: 'get' },
    { id: 'get-loop', source: 'get', target: 'loop' },
    { id: 'loop-email', source: 'loop', target: 'email', sourceHandle: 'body' },
  ],
};

const emailScope = (): VariableScope => ({
  variables: availableVariables(GRAPH, 'email', outputsOf, loopItemOf, factsOf),
  fields: fieldsAt(GRAPH, 'email', outputsOf, loopItemOf, factsOf),
  lists: availableLists(GRAPH, 'email', outputsOf),
  trigger: null,
  steps: {},
});

const sendEmailField = (key: string) =>
  window.yayMatikMeta.automation.steps.send_email?.fields.find((field) => field.key === key);

function Section({ n: number, title, children }: { n: number; title: string; children: ReactNode }) {
  return (
    <section className="bg-card flex flex-col gap-4 rounded-lg border p-4 shadow-xs">
      <h3 className="flex items-center gap-2 text-sm font-semibold">
        <span className="bg-primary/10 text-primary flex size-6 items-center justify-center rounded-full text-xs">
          {number}
        </span>
        {title}
      </h3>
      {children}
    </section>
  );
}

/** The day and time a scheduled broadcast's ISO time is in the store's time zone; tomorrow at 10:00 when none. */
function startingTime(sendAt: string | null): { day: Date; time: string } {
  if (!sendAt) {
    const tomorrow = new Date();
    tomorrow.setDate(tomorrow.getDate() + 1);
    return { day: new Date(tomorrow.getFullYear(), tomorrow.getMonth(), tomorrow.getDate()), time: '10:00' };
  }
  const [year, month, date] = formatDate(sendAt, 'Y-m-d').split('-').map(Number);
  return { day: new Date(year, month - 1, date), time: formatDate(sendAt, 'H:i') };
}

/** One page, four parts: who, what, a test, when. A broadcast that started sending never opens here. */
export function BroadcastComposer({ start }: { start: Broadcast }) {
  const navigate = useNavigate();
  const [segmentId, setSegmentId] = useState(start.segmentId);
  const [email, setEmail] = useState<BroadcastEmail>(start.email);
  const [when, setWhen] = useState<'now' | 'later'>(start.sendAt ? 'later' : 'now');
  const [day, setDay] = useState<Date | undefined>(() => startingTime(start.sendAt).day);
  const [time, setTime] = useState(() => startingTime(start.sendAt).time);
  const [testTo, setTestTo] = useState(window.yayMatikMeta.wp.testEmail);
  const [saved, setSaved] = useState(() => JSON.stringify({ segmentId: start.segmentId, email: start.email }));
  const [designing, setDesigning] = useState(false);
  const [preview, setPreview] = useState<EmailPreview | null>(null);
  const [busy, setBusy] = useState<'preview' | 'test' | null>(null);
  const [confirming, setConfirming] = useState(false);
  const segments = useSegmentsQuery();
  const audience = useAudienceQuery(segmentId);
  const save = useSaveBroadcastMutation();
  const send = useSendBroadcastMutation();

  const changes: BroadcastChanges = { segmentId, email };
  const dirty = JSON.stringify(changes) !== saved;
  const reach = audience.data ? audience.data.total - audience.data.unsubscribed : null;
  const sendAt = when === 'later' && day && /^\d{2}:\d{2}$/.test(time) ? `${format(day, 'yyyy-MM-dd')} ${time}` : null;
  const back = () => navigate('/segments?tab=broadcasts');
  const setField = (key: keyof BroadcastEmail) => (value: string) => setEmail((was) => ({ ...was, [key]: value }));

  /** Saved, then its id; null when the save failed. */
  const persist = async (): Promise<number | null> => {
    try {
      const made = await save.mutateAsync({ id: start.id, changes });
      setSaved(JSON.stringify(changes));
      return made.id;
    } catch (reason) {
      toast.error(errorMessage(reason));
      return null;
    }
  };

  const saveDraft = async () => {
    const id = await persist();
    if (!id) return;
    toast.success(__('Draft saved', 'yaymatik-automation-for-woocommerce'));
    if (!start.id) navigate(`/segments/broadcasts/${id}`, { replace: true });
  };

  const problem = !segmentId
    ? __('Choose a segment to send to.', 'yaymatik-automation-for-woocommerce')
    : !email.subject.trim()
      ? __('Give the email a subject.', 'yaymatik-automation-for-woocommerce')
      : !email.message.trim()
        ? __('Add a message: click Design email.', 'yaymatik-automation-for-woocommerce')
        : when === 'later' && !sendAt
          ? __('Choose a date and time.', 'yaymatik-automation-for-woocommerce')
          : null;

  const confirmSend = async () => {
    const id = await persist();
    if (!id) return;
    try {
      await send.mutateAsync({ id, sendAt });
      setConfirming(false);
      if (sendAt) {
        toast.success(__('Broadcast scheduled', 'yaymatik-automation-for-woocommerce'));
        back();
      } else navigate(`/segments/broadcasts/${id}`, { replace: true });
    } catch (reason) {
      toast.error(errorMessage(reason));
      // Saving dropped the old schedule: put it back so a refused change leaves the broadcast as it was.
      if (start.sendAt) send.mutate({ id, sendAt: formatDate(start.sendAt, 'Y-m-d H:i') });
      // A new broadcast is saved now: open it, so another try saves it rather than making one more.
      if (!start.id) {
        setConfirming(false);
        navigate(`/segments/broadcasts/${id}`, { replace: true });
      }
    }
  };

  const showPreview = async () => {
    setBusy('preview');
    try {
      setPreview(await previewBroadcast(changes));
    } catch (reason) {
      toast.error(errorMessage(reason));
    } finally {
      setBusy(null);
    }
  };

  const sendTest = async () => {
    setBusy('test');
    try {
      const result = await sendTestBroadcast({ ...changes, to: testTo.trim() });
      toast.success(
        /* translators: %s: email address */
        sprintf(__('Test email sent to %s', 'yaymatik-automation-for-woocommerce'), result.sentTo),
        result.sample ? { description: __('Sample data', 'yaymatik-automation-for-woocommerce') } : {},
      );
    } catch (reason) {
      toast.error(errorMessage(reason));
    } finally {
      setBusy(null);
    }
  };

  const customers = reach === null ? '' : n(reach);
  const primaryLabel =
    when === 'now'
      ? reach === null
        ? __('Send now', 'yaymatik-automation-for-woocommerce')
        : sprintf(
            /* translators: %s: how many customers */
            _n('Send to %s customer', 'Send to %s customers', reach, 'yaymatik-automation-for-woocommerce'),
            customers,
          )
      : reach === null
        ? __('Schedule', 'yaymatik-automation-for-woocommerce')
        : sprintf(
            /* translators: %s: how many customers */
            _n('Schedule for %s customer', 'Schedule for %s customers', reach, 'yaymatik-automation-for-woocommerce'),
            customers,
          );

  return (
    <div className="bg-background mx-4 my-6 flex max-w-7xl flex-col rounded-lg border 2xl:mx-auto">
      <div className="flex h-12 items-center gap-2 border-b px-4">
        <Button
          variant="ghost"
          size="icon-sm"
          aria-label={__('Back to broadcasts', 'yaymatik-automation-for-woocommerce')}
          onClick={back}
        >
          <ChevronLeft />
        </Button>
        <span className="text-muted-foreground">{__('Broadcasts', 'yaymatik-automation-for-woocommerce')}</span>
        <span className="text-muted-foreground" aria-hidden>
          /
        </span>
        <span className="flex-1 truncate font-medium">
          {start.email.subject || __('New broadcast', 'yaymatik-automation-for-woocommerce')}
        </span>
        <span className="text-muted-foreground text-xs">
          {start.status === 'scheduled' && start.sendAt && !dirty
            ? sprintf(
                /* translators: %s: date and time */
                __('Scheduled for %s', 'yaymatik-automation-for-woocommerce'),
                shortDayTime(start.sendAt),
              )
            : start.id && !dirty
              ? __('Draft saved', 'yaymatik-automation-for-woocommerce')
              : __('Unsaved changes', 'yaymatik-automation-for-woocommerce')}
        </span>
      </div>

      <div className="mx-auto flex w-full max-w-3xl flex-col gap-4 p-4">
        <Alert>
          <Info />
          <AlertTitle>{__('Send through an email service', 'yaymatik-automation-for-woocommerce')}</AlertTitle>
          <AlertDescription>
            <p>
              {__(
                'Thousands of emails from your host’s mail often land in spam. YaySMTP sends them through a service like SendGrid or Amazon SES. Emails go out in batches, so a large broadcast takes a while.',
                'yaymatik-automation-for-woocommerce',
              )}{' '}
              <a
                href={YAYSMTP_URL}
                target="_blank"
                rel="noreferrer"
                className="text-link underline-offset-2 hover:underline"
              >
                {__('Get YaySMTP', 'yaymatik-automation-for-woocommerce')}
              </a>
            </p>
          </AlertDescription>
        </Alert>

        <Section n={1} title={__('Audience', 'yaymatik-automation-for-woocommerce')}>
          <Field>
            <FieldLabel htmlFor="bc-segment">{__('Segment', 'yaymatik-automation-for-woocommerce')}</FieldLabel>
            <Select value={segmentId ? String(segmentId) : ''} onValueChange={(value) => setSegmentId(Number(value))}>
              <SelectTrigger id="bc-segment" className="w-full">
                <SelectValue placeholder={__('Choose a segment', 'yaymatik-automation-for-woocommerce')} />
              </SelectTrigger>
              <SelectContent>
                {segments.data?.map((segment) => (
                  <SelectItem key={segment.id} value={String(segment.id)}>
                    {segment.count === null ? segment.name : `${segment.name} · ${n(segment.count)}`}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </Field>
          {segmentId > 0 && <SlowNote />}
          {segmentId > 0 && (
            <div className="bg-muted/60 flex flex-col gap-0.5 rounded-[10px] p-2.5 text-sm" aria-live="polite">
              {audience.error ? (
                <p className="text-destructive">{audience.error.message}</p>
              ) : !audience.data || reach === null ? (
                <p className="text-muted-foreground">{__('Counting…', 'yaymatik-automation-for-woocommerce')}</p>
              ) : (
                <>
                  <p className="font-semibold">
                    {sprintf(
                      /* translators: 1: who gets it, 2: how many are in the segment */
                      __('%1$s of %2$s will get it', 'yaymatik-automation-for-woocommerce'),
                      n(reach),
                      n(audience.data.total),
                    )}
                  </p>
                  <p className="text-muted-foreground text-[12.5px]">
                    {sprintf(
                      /* translators: %s: how many unsubscribed */
                      _n(
                        '%s unsubscribed and won’t get it. Checked again when it sends.',
                        '%s unsubscribed and won’t get it. Checked again when it sends.',
                        audience.data.unsubscribed,
                        'yaymatik-automation-for-woocommerce',
                      ),
                      n(audience.data.unsubscribed),
                    )}
                  </p>
                </>
              )}
            </div>
          )}
        </Section>

        <Section n={2} title={__('Email', 'yaymatik-automation-for-woocommerce')}>
          <Field>
            <FieldLabel htmlFor="bc-subject">{__('Subject', 'yaymatik-automation-for-woocommerce')}</FieldLabel>
            <Input
              id="bc-subject"
              value={email.subject}
              onChange={(event) => setField('subject')(event.target.value)}
            />
          </Field>
          <Field>
            <FieldLabel htmlFor="bc-preheader">{__('Preview text', 'yaymatik-automation-for-woocommerce')}</FieldLabel>
            <Input
              id="bc-preheader"
              value={email.preheader}
              onChange={(event) => setField('preheader')(event.target.value)}
            />
            <FieldDescription>
              {__('Shown after the subject in most inboxes.', 'yaymatik-automation-for-woocommerce')}
            </FieldDescription>
          </Field>
          <div className="flex items-center gap-4 rounded-[10px] border p-3">
            <div className="bg-muted flex h-24 w-20 shrink-0 flex-col gap-1.5 rounded-md p-2" aria-hidden>
              <span className="bg-primary/30 h-3 rounded-sm" />
              <span className="bg-muted-foreground/20 h-8 rounded-sm" />
              <span className="bg-muted-foreground/20 h-1.5 rounded-sm" />
              <span className="bg-muted-foreground/20 h-1.5 w-2/3 rounded-sm" />
            </div>
            <div className="min-w-0 flex-1">
              <p className="text-sm font-medium">{__('Email design', 'yaymatik-automation-for-woocommerce')}</p>
              <p className="text-muted-foreground text-xs">
                {__(
                  'Same email designer as workflow emails. An unsubscribe link is added at the bottom.',
                  'yaymatik-automation-for-woocommerce',
                )}
              </p>
            </div>
            <LoadingButton
              variant="outline"
              size="sm"
              loading={busy === 'preview'}
              disabled={!!busy}
              onClick={showPreview}
            >
              <Eye />
              {__('Preview', 'yaymatik-automation-for-woocommerce')}
            </LoadingButton>
            <Button size="sm" onClick={() => setDesigning(true)}>
              <Palette />
              {__('Design email', 'yaymatik-automation-for-woocommerce')}
            </Button>
          </div>
        </Section>

        <Section n={3} title={__('Send a test', 'yaymatik-automation-for-woocommerce')}>
          <Field>
            <FieldLabel htmlFor="bc-test">{__('Send to', 'yaymatik-automation-for-woocommerce')}</FieldLabel>
            <div className="flex gap-2">
              <Input id="bc-test" type="email" value={testTo} onChange={(event) => setTestTo(event.target.value)} />
              <LoadingButton
                variant="outline"
                loading={busy === 'test'}
                disabled={!!busy || !testTo.trim()}
                onClick={sendTest}
              >
                <Send />
                {__('Send test', 'yaymatik-automation-for-woocommerce')}
              </LoadingButton>
            </div>
            <FieldDescription>
              {__(
                'The subject starts with [Test]. Uses the first customer’s data.',
                'yaymatik-automation-for-woocommerce',
              )}
            </FieldDescription>
          </Field>
        </Section>

        <Section n={4} title={__('When', 'yaymatik-automation-for-woocommerce')}>
          <RadioGroup value={when} onValueChange={(value) => setWhen(value as typeof when)} className="gap-2">
            <label className="flex items-center gap-2 text-sm">
              <RadioGroupItem value="now" />
              {__('Send now', 'yaymatik-automation-for-woocommerce')}
            </label>
            <label className="flex items-center gap-2 text-sm">
              <RadioGroupItem value="later" />
              {__('Schedule', 'yaymatik-automation-for-woocommerce')}
            </label>
          </RadioGroup>
          {when === 'later' && (
            <div className="flex flex-col gap-1.5">
              <div className="flex gap-2">
                <DatePicker
                  className="w-48"
                  value={day}
                  onValueChange={setDay}
                  placeholder={__('Choose a date', 'yaymatik-automation-for-woocommerce')}
                />
                <TimeInput
                  aria-label={__('Time', 'yaymatik-automation-for-woocommerce')}
                  pickerLabel={__('Choose a time', 'yaymatik-automation-for-woocommerce')}
                  value={time}
                  onChange={(event) => setTime(event.target.value)}
                />
              </div>
              <p className="text-muted-foreground text-[12.5px]">
                {sprintf(
                  /* translators: %s: time zone, e.g. "Asia/Ho_Chi_Minh" */
                  __('Store time (%s).', 'yaymatik-automation-for-woocommerce'),
                  storeZone(),
                )}
              </p>
            </div>
          )}
        </Section>

        <div className="flex items-center justify-end gap-2 border-t pt-4">
          <LoadingButton
            variant="outline"
            loading={save.isPending && !confirming}
            disabled={save.isPending || send.isPending}
            onClick={saveDraft}
          >
            {__('Save draft', 'yaymatik-automation-for-woocommerce')}
          </LoadingButton>
          <Button
            disabled={save.isPending || send.isPending}
            onClick={() => (problem ? toast.error(problem) : setConfirming(true))}
          >
            <Send />
            {primaryLabel}
          </Button>
        </div>
      </div>

      <DesignDialog open={designing} email={email} onChange={setEmail} onClose={() => setDesigning(false)} />
      <PreviewDialog
        preview={preview}
        sending={busy === 'test'}
        onSendTest={sendTest}
        onClose={() => setPreview(null)}
      />
      <ConfirmDialog
        open={confirming}
        onOpenChange={setConfirming}
        pending={save.isPending || send.isPending}
        title={
          sendAt
            ? __('Schedule this broadcast?', 'yaymatik-automation-for-woocommerce')
            : __('Send this broadcast now?', 'yaymatik-automation-for-woocommerce')
        }
        description={
          sendAt
            ? sprintf(
                /* translators: 1: date, 2: time */
                __(
                  'It sends on %1$s at %2$s, to whoever is in the segment then. You can change it until it starts.',
                  'yaymatik-automation-for-woocommerce',
                ),
                day ? format(day, 'PPP') : '',
                time,
              )
            : __(
                'It goes out to everyone in the segment who hasn’t unsubscribed. Once it starts, it can’t be changed or stopped.',
                'yaymatik-automation-for-woocommerce',
              )
        }
        confirmLabel={primaryLabel}
        onConfirm={confirmSend}
      />
    </div>
  );
}

/** Heading and message in the workflow email's editor; the variables are each customer's. */
function DesignDialog({
  open,
  email,
  onChange,
  onClose,
}: {
  open: boolean;
  email: BroadcastEmail;
  onChange: (email: BroadcastEmail) => void;
  onClose: () => void;
}) {
  const scope = useMemo(() => emailScope(), []);
  return (
    <Dialog open={open} onOpenChange={(next) => !next && onClose()}>
      <DialogContent className="sm:max-w-3xl">
        <DialogHeader>
          <DialogTitle>{__('Design email', 'yaymatik-automation-for-woocommerce')}</DialogTitle>
        </DialogHeader>
        <VariableScopeContext.Provider value={scope}>
          <div className="flex flex-col gap-4">
            <Field>
              <FieldLabel htmlFor="bc-heading">{sendEmailField('heading')?.label}</FieldLabel>
              <Input
                id="bc-heading"
                value={email.heading}
                onChange={(event) => onChange({ ...email, heading: event.target.value })}
              />
              <FieldDescription>{sendEmailField('heading')?.help}</FieldDescription>
            </Field>
            {open && (
              <RichTextEditor
                id="bc-message"
                label={sendEmailField('message')?.label ?? ''}
                variables
                value={email.message}
                onChange={(message) => onChange({ ...email, message })}
                onBlur={() => undefined}
                invalid={false}
                errors={[]}
              />
            )}
          </div>
        </VariableScopeContext.Provider>
        <DialogFooter>
          <Button onClick={onClose}>{__('Done', 'yaymatik-automation-for-woocommerce')}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
