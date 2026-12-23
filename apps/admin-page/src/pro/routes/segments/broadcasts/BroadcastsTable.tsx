import { useState } from 'react';
import { MoreHorizontal } from 'lucide-react';
import { useNavigate } from 'react-router';
import { __, sprintf } from '@wordpress/i18n';

import { shortDayTime } from '@/lib/helpers/date.helper';
import { Button } from '@/components/ui/button';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Skeleton } from '@/components/ui/skeleton';
import { toast } from '@/components/ui/sonner';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { errorMessage } from '@/routes/workflows/api/workflow.api';
import { ConfirmDialog } from '@/routes/workflows/shared/actions/WorkflowActions';
import {
  useBroadcastsQuery,
  useCopyBroadcastMutation,
  useDeleteBroadcastMutation,
  type BroadcastRow,
} from './broadcasts.query';
import { BroadcastStatusBadge, progressOf } from './BroadcastStatusBadge';

const n = (value: number) => new Intl.NumberFormat().format(value);
const none = <span className="text-muted-foreground">—</span>;
const count = (value: number | null | undefined) => (value === null || value === undefined ? none : n(value));

/** The Broadcasts tab: every broadcast with its status and, once it sends, its numbers. */
/** A table's header and three rows in grey, about the height of a short list, while it loads. */
export function RowsSkeleton({ columns }: { columns: number }) {
  return (
    <Table>
      <TableHeader>
        <TableRow>
          {Array.from({ length: columns }, (_, i) => (
            <TableHead key={i}>
              <Skeleton className="h-4 w-16" />
            </TableHead>
          ))}
        </TableRow>
      </TableHeader>
      <TableBody>
        {Array.from({ length: 3 }, (_, i) => (
          <TableRow key={i}>
            {Array.from({ length: columns }, (_, j) => (
              <TableCell key={j}>
                <Skeleton className="h-5" />
              </TableCell>
            ))}
          </TableRow>
        ))}
      </TableBody>
    </Table>
  );
}

export function BroadcastsTable() {
  const { data: broadcasts, error } = useBroadcastsQuery();
  const navigate = useNavigate();
  const [deleting, setDeleting] = useState<BroadcastRow | null>(null);
  const remove = useDeleteBroadcastMutation();
  const copy = useCopyBroadcastMutation();
  const open = (row: BroadcastRow) => navigate(`/segments/broadcasts/${row.id}`);
  const sendAgain = (row: BroadcastRow) =>
    copy.mutate(row.id, {
      onSuccess: (made) => navigate(`/segments/broadcasts/${made.id}`),
      onError: (reason) => toast.error(errorMessage(reason)),
    });

  if (error) return <p className="text-destructive px-2 py-10 text-center text-sm">{error.message}</p>;
  if (!broadcasts) return <RowsSkeleton columns={8} />;
  if (!broadcasts.length) {
    return (
      <p className="text-muted-foreground px-2 py-10 text-center text-sm">
        {__('No broadcasts yet. Click New broadcast to email a segment.', 'yaymatik-automation-for-woocommerce')}
      </p>
    );
  }

  return (
    <>
      <Table>
        <TableHeader>
          <TableRow>
            <TableHead>{__('Subject', 'yaymatik-automation-for-woocommerce')}</TableHead>
            <TableHead>{__('Segment', 'yaymatik-automation-for-woocommerce')}</TableHead>
            <TableHead>{__('Status', 'yaymatik-automation-for-woocommerce')}</TableHead>
            <TableHead>{__('Date', 'yaymatik-automation-for-woocommerce')}</TableHead>
            <TableHead className="text-right">{__('Sent', 'yaymatik-automation-for-woocommerce')}</TableHead>
            <TableHead className="text-right">{__('Failed', 'yaymatik-automation-for-woocommerce')}</TableHead>
            <TableHead className="text-right">{__('Unsubscribed', 'yaymatik-automation-for-woocommerce')}</TableHead>
            <TableHead className="w-12">
              <span className="sr-only">{__('Actions', 'yaymatik-automation-for-woocommerce')}</span>
            </TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {broadcasts.map((row) => {
            const started = row.status === 'sending' || row.status === 'sent';
            return (
              <TableRow key={row.id} className="cursor-pointer" onClick={() => open(row)}>
                <TableCell className="hover:text-primary font-medium">
                  {row.subject || (
                    <span className="text-muted-foreground">
                      {__('(no subject)', 'yaymatik-automation-for-woocommerce')}
                    </span>
                  )}
                </TableCell>
                <TableCell>
                  {row.segment ?? (
                    <span className="text-muted-foreground">
                      {row.segmentId
                        ? __('Deleted segment', 'yaymatik-automation-for-woocommerce')
                        : __('None yet', 'yaymatik-automation-for-woocommerce')}
                    </span>
                  )}
                </TableCell>
                <TableCell>
                  <BroadcastStatusBadge status={row.status} progress={progressOf(row.report)} />
                </TableCell>
                <TableCell className="text-muted-foreground">{shortDayTime(row.date)}</TableCell>
                <TableCell className="text-right tabular-nums">{started ? count(row.report?.sent) : none}</TableCell>
                <TableCell className="text-right tabular-nums">{started ? count(row.report?.failed) : none}</TableCell>
                <TableCell className="text-right tabular-nums">
                  {started ? count(row.report?.unsubscribed) : none}
                </TableCell>
                <TableCell onClick={(event) => event.stopPropagation()}>
                  <DropdownMenu modal={false}>
                    <DropdownMenuTrigger asChild>
                      <Button
                        variant="ghost"
                        size="icon-sm"
                        aria-label={sprintf(
                          /* translators: %s: broadcast subject */
                          __('Actions for %s', 'yaymatik-automation-for-woocommerce'),
                          row.subject,
                        )}
                      >
                        <MoreHorizontal />
                      </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" className="min-w-44">
                      <DropdownMenuItem onSelect={() => open(row)}>
                        {started
                          ? __('View report', 'yaymatik-automation-for-woocommerce')
                          : __('Edit', 'yaymatik-automation-for-woocommerce')}
                      </DropdownMenuItem>
                      <DropdownMenuItem onSelect={() => sendAgain(row)}>
                        {__('Send again to a segment', 'yaymatik-automation-for-woocommerce')}
                      </DropdownMenuItem>
                      {row.status !== 'sending' && (
                        <>
                          <DropdownMenuSeparator />
                          <DropdownMenuItem variant="destructive" onSelect={() => setDeleting(row)}>
                            {__('Delete', 'yaymatik-automation-for-woocommerce')}
                          </DropdownMenuItem>
                        </>
                      )}
                    </DropdownMenuContent>
                  </DropdownMenu>
                </TableCell>
              </TableRow>
            );
          })}
        </TableBody>
      </Table>
      <ConfirmDialog
        open={!!deleting}
        onOpenChange={(next) => !next && setDeleting(null)}
        pending={remove.isPending}
        destructive
        title={__('Delete broadcast?', 'yaymatik-automation-for-woocommerce')}
        description={
          deleting?.status === 'sent'
            ? __(
                'The email and its report are deleted. Emails already sent stay in inboxes.',
                'yaymatik-automation-for-woocommerce',
              )
            : __('The email is deleted and won’t be sent.', 'yaymatik-automation-for-woocommerce')
        }
        confirmLabel={__('Delete', 'yaymatik-automation-for-woocommerce')}
        onConfirm={() =>
          deleting &&
          remove.mutate(deleting.id, {
            onSuccess: () => setDeleting(null),
            onError: (reason) => toast.error(errorMessage(reason)),
          })
        }
      />
    </>
  );
}
