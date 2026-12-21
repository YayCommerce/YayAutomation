import { useEffect, useId, useState, type FormEvent } from 'react';
import type { TestPick, TestRunResult, Workflow } from '@yaymatik/types';
import { FlaskConical, Play } from 'lucide-react';
import { __ } from '@wordpress/i18n';

import { Button, LoadingButton } from '@/components/ui/button';
import {
  Dialog,
  DialogClose,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { toast } from '@/components/ui/sonner';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { useRunNowMutation, useTestRunMutation, useTestSubjectQuery } from '../../api/workflow.query';
import { workflowState } from '../ui/WorkflowStatusBadge';

const LOOKUP_DELAY_MS = 300;

/** What a test of this trigger starts on; null or missing = it can't be tested. */
const testPickOf = (triggerId: string | null | undefined): TestPick | null =>
  (triggerId && window.yayMatikMeta.automation.steps[triggerId]?.testPick) ?? null;

/**
 * Run now (a Manual workflow, as it runs) and Test run (the trigger opts in). `testTrigger` is the trigger a test
 * would run: the editor's, else the latest saved one. `before` runs first and stops the test on false.
 */
export function RunButtons({
  workflow,
  testTrigger,
  before,
  onStarted,
}: {
  workflow: Workflow;
  testTrigger: string | null | undefined;
  before?: () => Promise<boolean>;
  onStarted: (runId: string) => void;
}) {
  const liveTrigger = workflow.graph.nodes.find((node) => node.kind === 'trigger')?.data.block;
  const pick = testPickOf(testTrigger);
  return (
    <>
      {liveTrigger === 'manual' && <RunNowButton workflow={workflow} onStarted={onStarted} />}
      {pick !== null && <TestRunButton workflow={workflow} pick={pick} before={before} onStarted={onStarted} />}
    </>
  );
}

function RunNowButton({ workflow, onStarted }: { workflow: Workflow; onStarted: (runId: string) => void }) {
  const runNow = useRunNowMutation(workflow.id);
  const off = workflowState(workflow) !== 'active';
  const button = (
    <LoadingButton
      variant="outline"
      size="sm"
      loading={runNow.isPending}
      disabled={off}
      onClick={() =>
        runNow.mutate(undefined, {
          onSuccess: (run) => onStarted(run.id),
          onError: (error) => toast.error(error.message),
        })
      }
    >
      <Play />
      {__('Run now', 'yaymatik-automation-for-woocommerce')}
    </LoadingButton>
  );
  if (!off) return button;
  return (
    <Tooltip>
      {/* A disabled button gets no pointer events: the span takes the hover. */}
      <TooltipTrigger asChild>
        <span tabIndex={0}>{button}</span>
      </TooltipTrigger>
      <TooltipContent>{__('Turn the workflow on to run it', 'yaymatik-automation-for-woocommerce')}</TooltipContent>
    </Tooltip>
  );
}

function TestRunButton({
  workflow,
  pick,
  before,
  onStarted,
}: {
  workflow: Workflow;
  pick: TestPick;
  before?: () => Promise<boolean>;
  onStarted: (runId: string) => void;
}) {
  const testRun = useTestRunMutation(workflow.id);
  const [open, setOpen] = useState(false);
  const [saving, setSaving] = useState(false);

  const start = async (subject: number) => {
    setSaving(true);
    try {
      if (before && !(await before())) return;
    } finally {
      setSaving(false);
    }
    testRun.mutate(subject, {
      onSuccess: (result) => {
        setOpen(false);
        warnUnmatched(result);
        onStarted(result.run.id);
      },
      onError: (error) => toast.error(error.message),
    });
  };
  const pending = saving || testRun.isPending;

  return (
    <>
      <LoadingButton
        variant="outline"
        size="sm"
        loading={pick === '' && pending}
        disabled={pending}
        onClick={() => (pick === '' ? void start(0) : setOpen(true))}
      >
        <FlaskConical />
        {__('Test run', 'yaymatik-automation-for-woocommerce')}
      </LoadingButton>
      {pick !== '' && (
        <Dialog open={open} onOpenChange={(next) => !pending && setOpen(next)}>
          {/* Mounted per opening, so each one starts from the newest order. */}
          {open && <SubjectForm workflowId={workflow.id} pick={pick} pending={pending} onSubmit={start} />}
        </Dialog>
      )}
    </>
  );
}

const warnUnmatched = (result: TestRunResult) => {
  if (result.matched) return;
  toast.warning(
    __(
      'This order doesn’t match the trigger’s filters, so a live run would not start for it. The test ran anyway.',
      'yaymatik-automation-for-woocommerce',
    ),
  );
};

/** The id field, pre-filled with the newest order, and the line of what that id is. */
function SubjectForm({
  workflowId,
  pick,
  pending,
  onSubmit,
}: {
  workflowId: string;
  pick: 'order' | 'customer';
  pending: boolean;
  onSubmit: (subject: number) => void;
}) {
  const id = useId();
  const [value, setValue] = useState('');
  const typed = /^\d+$/.test(value.trim()) ? Number(value.trim()) : null;
  // First the newest order (0) for the pre-fill, then each id typed.
  const [asked, setAsked] = useState<number | null>(0);
  const [prefilled, setPrefilled] = useState(false);
  useEffect(() => {
    if (!prefilled) return;
    const timer = setTimeout(() => setAsked(typed), LOOKUP_DELAY_MS);
    return () => clearTimeout(timer);
  }, [prefilled, typed]);
  const lookup = useTestSubjectQuery(workflowId, asked ?? 0, asked !== null && (asked > 0 || !prefilled));
  if (!prefilled && (lookup.isError || (lookup.data && !lookup.isPlaceholderData))) {
    setPrefilled(true);
    if (lookup.data && lookup.data.subject > 0) setValue(String(lookup.data.subject));
  }
  const current = lookup.data && !lookup.isPlaceholderData && typed !== null && lookup.data.subject === typed;
  const notFound =
    pick === 'order'
      ? __('No order with this id', 'yaymatik-automation-for-woocommerce')
      : __('No customer with this id', 'yaymatik-automation-for-woocommerce');

  const submit = (event: FormEvent) => {
    event.preventDefault();
    if (typed !== null && typed > 0) onSubmit(typed);
  };

  return (
    <DialogContent>
      <form onSubmit={submit} className="contents">
        <DialogHeader>
          <DialogTitle>{__('Test run', 'yaymatik-automation-for-woocommerce')}</DialogTitle>
          <DialogDescription>
            {__(
              'Runs the latest saved version once on real data. Nothing is sent or changed.',
              'yaymatik-automation-for-woocommerce',
            )}
          </DialogDescription>
        </DialogHeader>
        <div className="grid gap-2">
          <Label htmlFor={id}>
            {pick === 'order'
              ? __('Order id', 'yaymatik-automation-for-woocommerce')
              : __('Customer user id', 'yaymatik-automation-for-woocommerce')}
          </Label>
          <Input
            id={id}
            inputMode="numeric"
            value={value}
            onChange={(event) => setValue(event.target.value)}
            aria-describedby={`${id}-line`}
          />
          <p id={`${id}-line`} aria-live="polite" className="text-muted-foreground-600 m-0 min-h-5 text-[13px]">
            {current ? (lookup.data?.line ?? notFound) : typed === null && value !== '' ? notFound : ''}
          </p>
        </div>
        <DialogFooter>
          <DialogClose asChild>
            <Button variant="outline" disabled={pending}>
              {__('Cancel', 'yaymatik-automation-for-woocommerce')}
            </Button>
          </DialogClose>
          <LoadingButton type="submit" loading={pending} disabled={!current || !lookup.data?.line}>
            {__('Run test', 'yaymatik-automation-for-woocommerce')}
          </LoadingButton>
        </DialogFooter>
      </form>
    </DialogContent>
  );
}
