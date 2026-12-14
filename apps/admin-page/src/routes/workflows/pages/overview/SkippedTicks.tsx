import type { Workflow } from '@yaymatik/types';
import { _n, sprintf } from '@wordpress/i18n';

import { shortDayTime } from '@/lib/helpers/date.helper';

/** Interval workflows: ticks that found the previous run still going. */
export function SkippedTicks({ workflow }: { workflow: Workflow }) {
  if (!workflow.skippedTicks || !workflow.lastSkippedAt) {
    return null;
  }
  return (
    <p className="text-muted-foreground mt-2 text-sm">
      {sprintf(
        /* translators: 1: number of ticks, 2: date and time, e.g. "Oct 2 at 3:39 PM" */
        _n(
          'Skipped %1$d tick, last %2$s: the previous run was still going.',
          'Skipped %1$d ticks, last %2$s: the previous run was still going.',
          workflow.skippedTicks,
          'yaymatik-automation-for-woocommerce',
        ),
        workflow.skippedTicks,
        shortDayTime(workflow.lastSkippedAt),
      )}
    </p>
  );
}
