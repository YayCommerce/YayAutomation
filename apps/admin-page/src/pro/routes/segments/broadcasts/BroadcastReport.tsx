import { ChevronLeft, Copy } from 'lucide-react';
import { useNavigate } from 'react-router';
import { __, sprintf } from '@wordpress/i18n';

import { formatTime, shortDayTime } from '@/lib/helpers/date.helper';
import { Button, LoadingButton } from '@/components/ui/button';
import { Progress } from '@/components/ui/progress';
import { toast } from '@/components/ui/sonner';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { errorMessage } from '@/routes/workflows/api/workflow.api';
import { useCopyBroadcastMutation, type Broadcast } from './broadcasts.query';
import { BroadcastStatusBadge, progressOf } from './BroadcastStatusBadge';

const n = (value: number | null) => (value === null ? '—' : new Intl.NumberFormat().format(value));

function Cell({ label, value, sub }: { label: string; value: string; sub?: string }) {
  return (
    <div className="flex flex-col gap-1 p-4">
      <span className="text-muted-foreground text-xs font-medium">{label}</span>
      <span className="truncate text-lg font-semibold tabular-nums">{value}</span>
      {sub && <span className="text-muted-foreground text-xs">{sub}</span>}
    </div>
  );
}

/** A broadcast that started sending: who it went to, what failed and why, read from its run. */
export function BroadcastReport({ broadcast }: { broadcast: Broadcast }) {
  const navigate = useNavigate();
  const copy = useCopyBroadcastMutation();
  const report = broadcast.report;
  const total = report?.total ?? null;
  const done = report?.done ?? null;
  const percent = total && done !== null ? Math.min(100, (done / total) * 100) : report?.finished ? 100 : 0;
  const sendAgain = () =>
    copy.mutate(broadcast.id, {
      onSuccess: (made) => navigate(`/segments/broadcasts/${made.id}`),
      onError: (reason) => toast.error(errorMessage(reason)),
    });
  const span =
    report?.startedAt &&
    (report.finishedAt
      ? sprintf(
          /* translators: 1: start date and time, 2: end time */
          __('%1$s – %2$s', 'yaymatik-automation-for-woocommerce'),
          shortDayTime(report.startedAt),
          formatTime(report.finishedAt),
        )
      : shortDayTime(report.startedAt));

  return (
    <div className="bg-background mx-4 my-6 flex max-w-7xl flex-col rounded-lg border 2xl:mx-auto">
      <div className="flex h-12 items-center gap-2 border-b px-4">
        <Button
          variant="ghost"
          size="icon-sm"
          aria-label={__('Back to broadcasts', 'yaymatik-automation-for-woocommerce')}
          onClick={() => navigate('/segments?tab=broadcasts')}
        >
          <ChevronLeft />
        </Button>
        <span className="text-muted-foreground">{__('Broadcasts', 'yaymatik-automation-for-woocommerce')}</span>
        <span className="text-muted-foreground" aria-hidden>
          /
        </span>
        <span className="truncate font-medium">{broadcast.email.subject}</span>
        <BroadcastStatusBadge status={broadcast.status} progress={progressOf(report)} />
        <span className="flex-1" />
        <LoadingButton variant="outline" size="sm" loading={copy.isPending} onClick={sendAgain}>
          <Copy />
          {__('Send again to a segment', 'yaymatik-automation-for-woocommerce')}
        </LoadingButton>
      </div>

      <div className="flex flex-col gap-3.5 p-4">
        {report?.error && (
          <p className="border-destructive/30 bg-destructive/10 text-destructive rounded-lg border p-3 text-sm">
            {report.error}
          </p>
        )}
        <div className="bg-card grid grid-cols-2 rounded-lg border md:grid-cols-4 md:divide-x">
          <Cell
            label={__('Segment', 'yaymatik-automation-for-woocommerce')}
            value={broadcast.segment ?? __('Deleted segment', 'yaymatik-automation-for-woocommerce')}
            sub={
              total === null
                ? undefined
                : sprintf(
                    /* translators: %s: how many customers */
                    __('%s in it when it sent', 'yaymatik-automation-for-woocommerce'),
                    n(total),
                  )
            }
          />
          <Cell
            label={__('Sent', 'yaymatik-automation-for-woocommerce')}
            value={n(report?.sent ?? null)}
            sub={span || undefined}
          />
          <Cell
            label={__('Failed', 'yaymatik-automation-for-woocommerce')}
            value={n(report?.failed ?? null)}
            sub={report?.failed ? __('Listed below', 'yaymatik-automation-for-woocommerce') : undefined}
          />
          <Cell
            label={__('Unsubscribed', 'yaymatik-automation-for-woocommerce')}
            value={n(report?.unsubscribed ?? null)}
            sub={__('Since it sent', 'yaymatik-automation-for-woocommerce')}
          />
        </div>

        <div className="bg-card flex flex-col gap-2 rounded-lg border p-3 shadow-xs">
          <div className="flex items-center justify-between text-sm">
            <span className="font-medium">{__('Sending', 'yaymatik-automation-for-woocommerce')}</span>
            <span className="text-muted-foreground tabular-nums">
              {total === null
                ? report?.finished
                  ? __('done', 'yaymatik-automation-for-woocommerce')
                  : __('Starting…', 'yaymatik-automation-for-woocommerce')
                : sprintf(
                    /* translators: 1: how many went through, 2: how many in all, 3: "done" or "in progress" */
                    __('%1$s of %2$s · %3$s', 'yaymatik-automation-for-woocommerce'),
                    n(done),
                    n(total),
                    report?.finished
                      ? __('done', 'yaymatik-automation-for-woocommerce')
                      : __('in progress', 'yaymatik-automation-for-woocommerce'),
                  )}
            </span>
          </div>
          <Progress value={percent} />
          {!!report?.skipped && (
            <p className="text-muted-foreground text-xs">
              {sprintf(
                /* translators: %s: how many */
                __('%s skipped: they unsubscribed before it sent.', 'yaymatik-automation-for-woocommerce'),
                n(report.skipped),
              )}
            </p>
          )}
        </div>

        {!!report?.failures.length && (
          <section className="flex flex-col gap-2">
            <h2 className="px-3 text-sm font-semibold">{__('Failed', 'yaymatik-automation-for-woocommerce')}</h2>
            <div className="bg-card overflow-x-auto rounded-lg border p-3 shadow-xs">
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>{__('Email', 'yaymatik-automation-for-woocommerce')}</TableHead>
                    <TableHead>{__('Reason', 'yaymatik-automation-for-woocommerce')}</TableHead>
                    <TableHead>{__('When', 'yaymatik-automation-for-woocommerce')}</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {report.failures.map((failure, index) => (
                    <TableRow key={`${failure.email}|${index}`}>
                      <TableCell>{failure.email || '—'}</TableCell>
                      <TableCell className="text-destructive">{failure.reason}</TableCell>
                      <TableCell className="text-muted-foreground">
                        {failure.at ? shortDayTime(failure.at) : '—'}
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
          </section>
        )}
      </div>
    </div>
  );
}
