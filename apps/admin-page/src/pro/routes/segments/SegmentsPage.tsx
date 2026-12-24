import { useState } from 'react';
import { LayoutTemplate, MoreHorizontal, Plus, Send } from 'lucide-react';
import { useNavigate, useSearchParams } from 'react-router';
import { __, _n, sprintf } from '@wordpress/i18n';

import { cn } from '@/lib/utils';
import { Button } from '@/components/ui/button';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Empty, EmptyContent, EmptyDescription, EmptyHeader, EmptyMedia, EmptyTitle } from '@/components/ui/empty';
import { Segmented, SegmentedItem } from '@/components/ui/segmented';
import { toast } from '@/components/ui/sonner';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { PageCard, PageTitle } from '@/components/widget/PageWidget';
import { errorMessage } from '@/routes/workflows/api/workflow.api';
import { WorkflowsEmptyIllustration } from '@/routes/workflows/pages/list/WorkflowIllustrations';
import { ConfirmDialog } from '@/routes/workflows/shared/actions/WorkflowActions';
import { tabBarClass, tabClass } from '@/routes/workflows/shared/ui/tabs';
import { useBroadcastsQuery } from './broadcasts/broadcasts.query';
import { BroadcastsTable, RowsSkeleton } from './broadcasts/BroadcastsTable';
import { SegmentRules } from './SegmentRules';
import { useDeleteSegmentMutation, useSegmentCountQuery, useSegmentsQuery, type SegmentRow } from './segments.query';
import { SlowNote } from './SlowNote';

const n = (value: number) => new Intl.NumberFormat().format(value);

/** Saved groups of customers and guests, and the broadcasts sent to them; `?tab=broadcasts` opens the second tab. */
export default function SegmentsPage() {
  const { data: segments, error } = useSegmentsQuery();
  // Loads the Broadcasts tab with the page, so switching to it shows no loading step.
  useBroadcastsQuery();
  const [params, setParams] = useSearchParams();
  const tab = params.get('tab') === 'broadcasts' ? 'broadcasts' : 'segments';
  const setTab = (next: typeof tab) => setParams(next === 'broadcasts' ? { tab: next } : {}, { replace: true });
  const navigate = useNavigate();
  const templates = () => navigate('/segments/templates');
  const create = () => navigate('/segments/new');
  const empty = segments?.length === 0;

  return (
    <PageCard>
      <div className="flex min-h-9 flex-wrap items-center justify-between gap-4">
        <PageTitle>
          {__('Segments', 'yaymatik-automation-for-woocommerce')}
          {!!segments?.length && <span className="text-muted-foreground text-sm font-normal">{segments.length}</span>}
        </PageTitle>
        {!!segments?.length && tab === 'broadcasts' && (
          <Button onClick={() => navigate('/segments/broadcasts/new')}>
            <Send />
            {__('New broadcast', 'yaymatik-automation-for-woocommerce')}
          </Button>
        )}
        {!!segments?.length && tab === 'segments' && (
          <div className="flex items-center gap-2">
            <Button variant="outline" onClick={templates}>
              <LayoutTemplate />
              {__('Segment templates', 'yaymatik-automation-for-woocommerce')}
            </Button>
            <Button onClick={create}>
              <Plus />
              {__('Create segment', 'yaymatik-automation-for-woocommerce')}
            </Button>
          </div>
        )}
      </div>

      <SlowNote className="mt-6" />

      {error ? (
        <p className="text-destructive mt-6 text-sm">{error.message}</p>
      ) : empty ? (
        <Empty className="py-20">
          <EmptyHeader className="max-w-md">
            <EmptyMedia>
              <WorkflowsEmptyIllustration />
            </EmptyMedia>
            <EmptyTitle className="text-base">
              {__('Group your customers', 'yaymatik-automation-for-woocommerce')}
            </EmptyTitle>
            <EmptyDescription>
              {__(
                'A segment is a saved group of customers and guests, like VIPs or lapsed buyers. Use it in workflows or send it one email.',
                'yaymatik-automation-for-woocommerce',
              )}
            </EmptyDescription>
          </EmptyHeader>
          <EmptyContent className="flex-row justify-center">
            <Button variant="secondary" onClick={templates}>
              <LayoutTemplate />
              {__('Start from a template', 'yaymatik-automation-for-woocommerce')}
            </Button>
            <Button onClick={create}>
              <Plus />
              {__('Build your own', 'yaymatik-automation-for-woocommerce')}
            </Button>
          </EmptyContent>
        </Empty>
      ) : (
        <div className="bg-card mt-6 rounded-[10px] border p-3">
          <Segmented
            value={tab}
            onValueChange={(value) => value && setTab(value as typeof tab)}
            shape="square"
            className={cn(tabBarClass, 'mb-3')}
          >
            <SegmentedItem value="segments" className={tabClass}>
              {__('Segments', 'yaymatik-automation-for-woocommerce')}
            </SegmentedItem>
            <SegmentedItem value="broadcasts" className={tabClass}>
              {__('Broadcasts', 'yaymatik-automation-for-woocommerce')}
            </SegmentedItem>
          </Segmented>
          <div className="overflow-x-auto">
            {tab === 'broadcasts' ? (
              <BroadcastsTable />
            ) : segments ? (
              <SegmentsTable segments={segments} />
            ) : (
              <RowsSkeleton columns={5} />
            )}
          </div>
        </div>
      )}
    </PageCard>
  );
}

function SegmentsTable({ segments }: { segments: SegmentRow[] }) {
  const navigate = useNavigate();
  const [deleting, setDeleting] = useState<SegmentRow | null>(null);
  const remove = useDeleteSegmentMutation();
  const open = (segment: SegmentRow) => navigate(`/segments/${segment.id}`);

  return (
    <>
      <Table>
        <TableHeader>
          <TableRow>
            <TableHead>{__('Name', 'yaymatik-automation-for-woocommerce')}</TableHead>
            <TableHead>{__('Rules', 'yaymatik-automation-for-woocommerce')}</TableHead>
            <TableHead className="text-right">
              {__('Customers and guests', 'yaymatik-automation-for-woocommerce')}
            </TableHead>
            <TableHead>{__('Used by', 'yaymatik-automation-for-woocommerce')}</TableHead>
            <TableHead className="w-12">
              <span className="sr-only">{__('Actions', 'yaymatik-automation-for-woocommerce')}</span>
            </TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {segments.map((segment) => (
            <TableRow key={segment.id} className="cursor-pointer" onClick={() => open(segment)}>
              <TableCell className="hover:text-primary font-medium">{segment.name}</TableCell>
              <TableCell className="text-muted-foreground">
                <SegmentRules criteria={segment} />
              </TableCell>
              <TableCell
                className="text-right tabular-nums"
                title={__('Counted when the page opened', 'yaymatik-automation-for-woocommerce')}
              >
                {window.yayMatikPro.segmentsSlow ? <Count id={segment.id} /> : <Shown count={segment.count} />}
              </TableCell>
              <TableCell className="text-muted-foreground">
                {[
                  segment.workflows &&
                    sprintf(
                      /* translators: %d: how many workflows */
                      _n('%d workflow', '%d workflows', segment.workflows, 'yaymatik-automation-for-woocommerce'),
                      segment.workflows,
                    ),
                  segment.broadcasts &&
                    sprintf(
                      /* translators: %d: how many broadcasts */
                      _n('%d broadcast', '%d broadcasts', segment.broadcasts, 'yaymatik-automation-for-woocommerce'),
                      segment.broadcasts,
                    ),
                ]
                  .filter(Boolean)
                  .join(' · ') || '—'}
              </TableCell>
              <TableCell onClick={(event) => event.stopPropagation()}>
                <DropdownMenu modal={false}>
                  <DropdownMenuTrigger asChild>
                    <Button
                      variant="ghost"
                      size="icon-sm"
                      aria-label={sprintf(
                        /* translators: %s: segment name */
                        __('Actions for %s', 'yaymatik-automation-for-woocommerce'),
                        segment.name,
                      )}
                    >
                      <MoreHorizontal />
                    </Button>
                  </DropdownMenuTrigger>
                  <DropdownMenuContent align="end" className="min-w-44">
                    <DropdownMenuItem onSelect={() => open(segment)}>
                      {__('Edit', 'yaymatik-automation-for-woocommerce')}
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem variant="destructive" onSelect={() => setDeleting(segment)}>
                      {__('Delete', 'yaymatik-automation-for-woocommerce')}
                    </DropdownMenuItem>
                  </DropdownMenuContent>
                </DropdownMenu>
              </TableCell>
            </TableRow>
          ))}
        </TableBody>
      </Table>
      <ConfirmDialog
        open={!!deleting}
        onOpenChange={(next) => !next && setDeleting(null)}
        pending={remove.isPending}
        destructive
        title={__('Delete segment?', 'yaymatik-automation-for-woocommerce')}
        description={
          deleting?.workflows || deleting?.broadcasts
            ? __(
                'Workflows using it will match no one until you change them, and its unsent broadcasts can’t send.',
                'yaymatik-automation-for-woocommerce',
              )
            : __('Only the segment is deleted. No customer or order changes.', 'yaymatik-automation-for-woocommerce')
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

function Shown({ count }: { count: number | null }) {
  return count === null ? <span className="text-muted-foreground">—</span> : <>{n(count)}</>;
}

/** On a slow store each count loads on its own, so the list never waits for the slowest. */
function Count({ id }: { id: number }) {
  const { data, isPending } = useSegmentCountQuery(id);
  if (isPending)
    return <span className="text-muted-foreground">{__('Counting…', 'yaymatik-automation-for-woocommerce')}</span>;
  return <Shown count={data?.count ?? null} />;
}
