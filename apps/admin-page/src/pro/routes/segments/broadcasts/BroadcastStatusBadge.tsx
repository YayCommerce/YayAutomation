import { __ } from '@wordpress/i18n';

import { cn } from '@/lib/utils';
import { Badge } from '@/components/ui/badge';
import { appBadge } from '@/routes/workflows/shared/ui/WorkflowStatusBadge';
import type { BroadcastReport, BroadcastStatus } from './broadcasts.query';

const tones: Record<BroadcastStatus, string> = {
  draft: 'bg-primary/14 text-link',
  scheduled: 'bg-warning-soft text-warning-soft-foreground',
  sending: 'bg-primary/14 text-link',
  sent: 'bg-success/15 text-success-soft-foreground',
};

const labels: Record<BroadcastStatus, () => string> = {
  draft: () => __('Draft', 'yaymatik-automation-for-woocommerce'),
  scheduled: () => __('Scheduled', 'yaymatik-automation-for-woocommerce'),
  sending: () => __('Sending', 'yaymatik-automation-for-woocommerce'),
  sent: () => __('Sent', 'yaymatik-automation-for-woocommerce'),
};

/** How far a sending broadcast is, "42%"; null before its count is known. */
export function progressOf(report: Pick<BroadcastReport, 'done' | 'total'> | null): string | null {
  if (!report || report.total === null || report.done === null) return null;
  return report.total > 0 ? `${Math.min(100, Math.floor((report.done / report.total) * 100))}%` : null;
}

export function BroadcastStatusBadge({ status, progress }: { status: BroadcastStatus; progress?: string | null }) {
  const label = labels[status]();
  return (
    <Badge variant="secondary" className={cn(appBadge, tones[status])}>
      {status === 'sending' && progress ? `${label} ${progress}` : label}
    </Badge>
  );
}
