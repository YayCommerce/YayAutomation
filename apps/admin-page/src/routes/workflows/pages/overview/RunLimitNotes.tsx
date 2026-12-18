import type { Workflow } from '@yaymatik/types';
import { __, _n, sprintf } from '@wordpress/i18n';

import { shortDayTime } from '@/lib/helpers/date.helper';
import { limitText } from './runLimit';

/** Under the summary: the run limit, and the starts it refused since the workflow was last turned on. */
export function RunLimitNotes({ workflow }: { workflow: Workflow }) {
  const limit = limitText(workflow.settings.runLimit);
  if (!limit) {
    return null;
  }
  return (
    <div className="text-muted-foreground mt-2 grid gap-1 text-sm">
      <p>
        {sprintf(
          /* translators: %s: the limit, e.g. "100 per hour, 500 per day" */
          __('Run limit: %s', 'yaymatik-automation-for-woocommerce'),
          limit,
        )}
      </p>
      {workflow.refusedRuns > 0 && workflow.lastRefusedAt && (
        <p>
          {sprintf(
            /* translators: 1: number of runs, 2: date and time, e.g. "Oct 2 at 3:39 PM" */
            _n(
              'Skipped %1$d run over the limit, last %2$s.',
              'Skipped %1$d runs over the limit, last %2$s.',
              workflow.refusedRuns,
              'yaymatik-automation-for-woocommerce',
            ),
            workflow.refusedRuns,
            shortDayTime(workflow.lastRefusedAt),
          )}
        </p>
      )}
    </div>
  );
}
