import { useEffect, useState, type ReactNode } from 'react';
import type { RunDetail, RunStepRow, StepId, WorkflowNodeKind } from '@yaymatik/types';
import { ChevronDown, ChevronLeft, ChevronRight } from 'lucide-react';
import { __, _n, sprintf } from '@wordpress/i18n';

import { shortDayTime } from '@/lib/helpers/date.helper';
import { cn } from '@/lib/utils';
import { Button } from '@/components/ui/button';
import { Collapsible, CollapsibleContent, CollapsibleTrigger } from '@/components/ui/collapsible';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Skeleton } from '@/components/ui/skeleton';
import { toast } from '@/components/ui/sonner';
import { ExplainFailure } from '@/mati/ExplainFailure';
import { matiOn } from '@/mati/mati.api';
import { ApiError } from '../../api/workflow.api';
import { useRunItemsQuery, useRunQuery } from '../../api/workflow.query';
import { RunStatusBadge } from '../../shared/ui/RunStatus';
import { stepOf, type Step } from '../../steps';
import { StepTile } from '../../steps/core/StepTile';
import { DeliveryStatus, shownDelivery, type EmailDelivery } from './DeliveryStatus';
import { ReplayRun } from './ReplayRun';
import { retryNote, stepResult, testNote } from './runResults';

/** One run of this workflow from the right; a missing run or another workflow's closes with "Run not found.". */
export function RunDetailSheet({
  workflowId,
  runId,
  onClose,
}: {
  workflowId: string;
  runId: string | null;
  onClose: () => void;
}) {
  const { data: run, error } = useRunQuery(workflowId, runId);
  const notFound = !!runId && (run ? run.workflowId !== workflowId : error instanceof ApiError && error.status === 404);

  useEffect(() => {
    if (!notFound) return;
    // The id keeps one toast when the effect runs twice (React's development mode).
    toast.error(__('Run not found.', 'yaymatik-automation-for-woocommerce'), { id: 'run-not-found' });
    onClose();
  }, [notFound, onClose]);

  // Keeps the last run on screen while the sheet slides closed (`runId` is already null by then).
  const [lastShown, setLastShown] = useState<RunDetail | null>(null);
  if (run && !notFound && run !== lastShown) setLastShown(run);
  const shown = runId ? (run && !notFound ? run : null) : lastShown;

  return (
    <Sheet open={!!runId && !notFound} onOpenChange={(open) => !open && onClose()}>
      <SheetContent className="gap-0">
        <SheetHeader className="h-13.5 flex-row items-center gap-3 py-0 pe-12">
          <SheetTitle className="min-w-0 truncate">
            {shown ? (
              shown.subjectUrl ? (
                <a href={shown.subjectUrl} className="text-link hover:underline">
                  {shown.subjectLabel}
                </a>
              ) : (
                shown.subjectLabel
              )
            ) : (
              <Skeleton className="h-5 w-32" />
            )}
          </SheetTitle>
          <SheetDescription asChild>
            <div className="flex shrink-0 items-center gap-2">
              {shown && <RunStatusBadge run={shown} />}
              {shown?.status === 'failed' && shown.mode !== 'test' && <ReplayRun workflowId={workflowId} run={shown} />}
            </div>
          </SheetDescription>
        </SheetHeader>
        <div className="min-h-0 flex-1 overflow-y-auto p-5">
          {shown?.mode === 'test' && (
            <p className="bg-muted text-muted-foreground-600 mb-4 rounded-md px-3 py-2 text-[13px]">
              {__('Test run — nothing was sent or changed', 'yaymatik-automation-for-woocommerce')}
            </p>
          )}
          {matiOn() && shown && (shown.status === 'failed' || shown.steps.some((step) => step.status === 'failed')) && (
            <div className="mb-4">
              <ExplainFailure key={shown.id} runId={shown.id} />
            </div>
          )}
          {shown ? (
            <RunSteps run={shown} />
          ) : error ? (
            <p className="text-muted-foreground text-sm">{error.message}</p>
          ) : (
            <Skeleton className="h-40 w-full" />
          )}
          {/* Why the run ended, unless a step already says it (e.g. cancelled before its next step). */}
          {shown?.error && !shown.steps.some((step) => step.error === shown.error) && (
            <p className="text-muted-foreground mt-4 text-sm">{shown.error}</p>
          )}
          {shown?.status === 'failed' && shown.replayBlocked && (
            <p className="text-muted-foreground mt-3 text-sm">{shown.replayBlocked}</p>
          )}
          {/* Its own line: the reason may sit on a step's row or below the steps. */}
          {shown?.stoppedByOrderUrl && (
            <a href={shown.stoppedByOrderUrl} className="text-link mt-3 block text-sm hover:underline">
              {__('View order', 'yaymatik-automation-for-woocommerce')}
            </a>
          )}
        </div>
      </SheetContent>
    </Sheet>
  );
}

/** The trigger, then each step that ran; steps not reached aren't listed. */
function RunSteps({ run }: { run: RunDetail }) {
  const trigger = stepNamed(run.triggerId);
  return (
    <ol className="flex flex-col gap-4">
      <StepLine
        kind="trigger"
        stepDef={trigger}
        label={trigger?.label ?? run.triggerId}
        result={run.facts.map((fact) => `${fact.label}: ${fact.value}`).join(', ')}
        time={run.startedAt}
      />
      <StepRows rows={run.steps} run={run} />
    </ol>
  );
}

function StepRows({ rows, run }: { rows: RunStepRow[]; run: RunDetail }) {
  return rows.map((step) => {
    const stepDef = step.stepType ? stepNamed(step.stepType) : undefined;
    return (
      <StepLine
        key={step.id}
        kind={stepDef?.kind ?? 'action'}
        stepDef={stepDef}
        label={stepDef?.label ?? __('Removed step', 'yaymatik-automation-for-woocommerce')}
        result={step.items !== undefined ? loopResult(step, run) : stepResult(step, run)}
        note={
          retryNote(step) ??
          testNote(step) ??
          (step.items !== undefined && step.status === 'completed' ? (step.error ?? undefined) : undefined)
        }
        delivery={shownDelivery(step.output.delivery, step.status)}
        time={step.finishedAt ?? step.startedAt}
      >
        {step.items !== undefined && <LoopItems row={step} run={run} />}
        {stepDef?.Detail && <stepDef.Detail step={step} />}
        {step.calledRun &&
          (step.calledRun.url ? (
            <a href={step.calledRun.url} className="text-link text-[13px] hover:underline">
              {step.calledRun.label}
            </a>
          ) : (
            <span className="text-muted-foreground text-[13px]">{step.calledRun.label}</span>
          ))}
      </StepLine>
    );
  });
}

/** "3 items", or the item a loop is on while it runs. */
function loopResult(step: RunStepRow, run: RunDetail) {
  if (step.status === 'running' && step.currentItem) {
    return run.status === 'waiting'
      ? /* translators: %d: item number, e.g. 2 */
        sprintf(__('Waiting in item %d', 'yaymatik-automation-for-woocommerce'), step.currentItem)
      : /* translators: %d: item number, e.g. 2 */
        sprintf(__('On item %d', 'yaymatik-automation-for-woocommerce'), step.currentItem);
  }
  if (step.status === 'skipped' || step.status === 'failed' || step.status === 'cancelled') return step.error ?? '';
  const count = Number(step.output.count ?? 0);
  /* translators: %d: number of items */
  return sprintf(_n('%d item', '%d items', count, 'yaymatik-automation-for-woocommerce'), count);
}

/** A loop's items, a page at a time, each with the steps it ran; the first one open. */
function LoopItems({ row, run }: { row: RunStepRow; run: RunDetail }) {
  const [page, setPage] = useState(1);
  const brought = page === 1 ? row.items : null;
  const { data, error } = useRunItemsQuery(run.workflowId, run.id, row.id, page, !brought);
  const items = brought ?? data;
  // Until the asked page comes, the one shown is another: no paging from it. Not `isPlaceholderData`: on the
  // page the run brought, the disabled query still holds the last page it read as a placeholder.
  const busy = !items || items.page !== page;
  const pages = items?.pages ?? row.items?.pages ?? 1;
  if (items?.count === 0) return null;
  return (
    <div className="mt-2 flex flex-col gap-2">
      {error ? (
        <p className="text-muted-foreground m-0 text-xs">{error.message}</p>
      ) : !items ? (
        <Skeleton className="h-5 w-24" />
      ) : (
        items.list.map((item, i) => (
          <Collapsible key={item.path} defaultOpen={items.page === 1 && i === 0}>
            <div className="flex items-center gap-2">
              <CollapsibleTrigger className="group text-muted-foreground-600 flex items-center gap-1 text-[13px] font-medium">
                <ChevronDown
                  className="size-3.5 transition-transform group-data-[state=closed]:-rotate-90"
                  aria-hidden
                />
                {/* translators: %d: item number, e.g. 2 */}
                {sprintf(__('Item %d', 'yaymatik-automation-for-woocommerce'), item.index)}
              </CollapsibleTrigger>
              {item.item &&
                (item.item.url ? (
                  <a href={item.item.url} className="text-[13px] underline-offset-2 hover:underline">
                    {item.item.label}
                  </a>
                ) : (
                  <span className="text-muted-foreground text-[13px]">{item.item.label}</span>
                ))}
            </div>
            <CollapsibleContent>
              <ol className="flex flex-col gap-4 pt-3 pb-1">
                <StepRows rows={item.steps} run={run} />
              </ol>
            </CollapsibleContent>
          </Collapsible>
        ))
      )}
      {pages > 1 && (
        <div className="flex items-center gap-1">
          <Button
            variant="ghost"
            size="icon-sm"
            aria-label={__('Previous page', 'yaymatik-automation-for-woocommerce')}
            disabled={page === 1 || (busy && !error)}
            onClick={() => setPage(page - 1)}
          >
            <ChevronLeft />
          </Button>
          <span className="text-muted-foreground text-xs">
            {/* translators: 1: page number, 2: number of pages */}
            {sprintf(
              __('Page %1$d of %2$d', 'yaymatik-automation-for-woocommerce'),
              error || !items ? page : items.page,
              pages,
            )}
          </span>
          <Button
            variant="ghost"
            size="icon-sm"
            aria-label={__('Next page', 'yaymatik-automation-for-woocommerce')}
            disabled={page >= pages || busy}
            onClick={() => setPage(page + 1)}
          >
            <ChevronRight />
          </Button>
        </div>
      )}
    </div>
  );
}

/** A step by id, as the canvas finds it: a step of a plugin that is off included. */
const stepNamed = (id: string) => stepOf({ block: id as StepId, config: {} });

function StepLine({
  kind,
  stepDef,
  label,
  result,
  note,
  delivery,
  time,
  children,
}: {
  kind: WorkflowNodeKind;
  stepDef: Step | undefined;
  label: string;
  result?: string;
  /** A muted line under the result, e.g. why a loop stopped early. */
  note?: string;
  delivery?: EmailDelivery;
  time: string | null;
  /** A loop's items. */
  children?: ReactNode;
}) {
  return (
    // A row with no detail line centres its title on the tile; with one, both lines start at its top.
    <li className={cn('flex gap-3', result ? 'items-start' : 'items-center')}>
      <StepTile
        kind={kind}
        icon={stepDef?.icon}
        empty={!stepDef}
        className={stepDef?.inactive ? 'opacity-60 grayscale' : undefined}
      />
      <div className="min-w-0 flex-1">
        <div className="flex items-baseline justify-between gap-3">
          <span className="truncate text-sm font-medium">{label}</span>
          {time && <span className="text-muted-foreground shrink-0 text-xs">{shortDayTime(time)}</span>}
        </div>
        {result && <p className="text-muted-foreground-600 m-0 text-[13px] wrap-break-word">{result}</p>}
        {note && <p className="text-muted-foreground m-0 text-xs wrap-break-word">{note}</p>}
        {delivery && <DeliveryStatus delivery={delivery} />}
        {children}
      </div>
    </li>
  );
}
