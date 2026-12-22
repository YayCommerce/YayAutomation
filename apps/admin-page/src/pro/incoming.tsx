import { useState } from 'react';
import { Copy, ExternalLink, RotateCw } from 'lucide-react';
import { useNavigate } from 'react-router';
import { __ } from '@wordpress/i18n';

import { shortDayTime } from '@/lib/helpers/date.helper';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { toast } from '@/components/ui/sonner';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { mutedBadge, okBadge, warnBadge } from '@/routes/integrations/ui';
import { errorMessage } from '@/routes/workflows/api/workflow.api';
import { ConfirmDialog } from '@/routes/workflows/shared/actions/WorkflowActions';
import { copyText } from './routes/integrations/copyText';
import { useHooksQuery, useRotateSecretMutation, type IncomingHookRow } from './routes/integrations/hooks.query';

/** PHP `Pro\Boot` registers the hook routes only with a license. */
// `wp_localize_script()` sends it as the string "1".
const licensed = !!window.yayMatikPro.licensed;

const statuses: Record<IncomingHookRow['status'], { label: string; className: string }> = {
  receiving: { label: __('Receiving', 'yaymatik-automation-for-woocommerce'), className: okBadge },
  limited: { label: __('Rate-limited', 'yaymatik-automation-for-woocommerce'), className: warnBadge },
  off: { label: __('Paused: workflow off', 'yaymatik-automation-for-woocommerce'), className: mutedBadge },
};

/** Every incoming webhook of the site: each workflow that starts with Webhook received has one. */
export function IncomingTab() {
  const { data, isPending, error } = useHooksQuery(licensed);
  const rotate = useRotateSecretMutation();
  const navigate = useNavigate();
  const [rotating, setRotating] = useState<string | null>(null);
  const rows = licensed ? (data ?? []) : [];
  const open = (row: IncomingHookRow) => navigate(`/workflows/${row.workflowId}/edit`);

  let body;
  if (licensed && isPending) {
    body = (
      <TableRow>
        <TableCell colSpan={6}>
          <Skeleton className="h-5 w-full" />
        </TableCell>
      </TableRow>
    );
  } else if (error || rows.length === 0) {
    body = (
      <TableRow>
        <TableCell colSpan={6} className="text-muted-foreground py-8 text-center text-[13px]">
          {error
            ? errorMessage(error)
            : __(
                'No incoming webhooks yet. A workflow that starts with Webhook received gets one.',
                'yaymatik-automation-for-woocommerce',
              )}
        </TableCell>
      </TableRow>
    );
  } else {
    body = rows.map((row) => (
      <TableRow key={row.workflowId}>
        <TableCell>
          <div className="flex items-center gap-1">
            <span className="text-muted-foreground max-w-56 truncate font-mono text-xs" title={row.url}>
              …{row.url.slice(row.url.indexOf('/hooks/'))}
            </span>
            <Button
              variant="ghost"
              size="icon-sm"
              aria-label={__('Copy URL', 'yaymatik-automation-for-woocommerce')}
              onClick={() => copyText(row.url)}
            >
              <Copy />
            </Button>
          </div>
        </TableCell>
        <TableCell className="hover:text-primary cursor-pointer font-medium" onClick={() => open(row)}>
          {row.workflow}
        </TableCell>
        <TableCell className="text-muted-foreground">{row.lastCallAt ? shortDayTime(row.lastCallAt) : '—'}</TableCell>
        <TableCell className="text-right tabular-nums">{row.callsToday.toLocaleString()}</TableCell>
        <TableCell>
          <Badge variant="secondary" className={statuses[row.status].className}>
            {statuses[row.status].label}
          </Badge>
        </TableCell>
        <TableCell>
          <div className="flex justify-end">
            <Button
              variant="ghost"
              size="icon-sm"
              aria-label={__('Rotate secret', 'yaymatik-automation-for-woocommerce')}
              onClick={() => setRotating(row.workflowId)}
            >
              <RotateCw />
            </Button>
            <Button
              variant="ghost"
              size="icon-sm"
              aria-label={__('Open workflow', 'yaymatik-automation-for-woocommerce')}
              onClick={() => open(row)}
            >
              <ExternalLink />
            </Button>
          </div>
        </TableCell>
      </TableRow>
    ));
  }

  return (
    <div className="overflow-x-auto">
      <Table>
        <TableHeader>
          <TableRow>
            <TableHead>{__('URL', 'yaymatik-automation-for-woocommerce')}</TableHead>
            <TableHead>{__('Workflow', 'yaymatik-automation-for-woocommerce')}</TableHead>
            <TableHead>{__('Last call', 'yaymatik-automation-for-woocommerce')}</TableHead>
            <TableHead className="text-right">{__('Calls today', 'yaymatik-automation-for-woocommerce')}</TableHead>
            <TableHead>{__('Status', 'yaymatik-automation-for-woocommerce')}</TableHead>
            <TableHead className="w-20">
              <span className="sr-only">{__('Actions', 'yaymatik-automation-for-woocommerce')}</span>
            </TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>{body}</TableBody>
      </Table>
      <ConfirmDialog
        open={!!rotating}
        onOpenChange={(next) => !next && setRotating(null)}
        pending={rotate.isPending}
        title={__('Make a new secret?', 'yaymatik-automation-for-woocommerce')}
        description={__(
          'Calls with the old secret are refused from now on. Give the new one to the other service.',
          'yaymatik-automation-for-woocommerce',
        )}
        confirmLabel={__('Make a new one', 'yaymatik-automation-for-woocommerce')}
        onConfirm={() =>
          rotating &&
          rotate.mutate(rotating, {
            onSuccess: () => {
              setRotating(null);
              toast.success(
                __('New secret made. Copy it from the workflow’s trigger.', 'yaymatik-automation-for-woocommerce'),
              );
            },
            onError: (reason) => toast.error(errorMessage(reason)),
          })
        }
      />
    </div>
  );
}
