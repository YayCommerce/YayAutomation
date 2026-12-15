import { __ } from '@wordpress/i18n';

import { defineStep } from '../../core/defineStep';
import { NoSettings } from '../core/NoSettings';

/** From includes/Workflow/Triggers/RunFailed.php, which has no fields: only what to know. */
export const runFailedStep = defineStep({
  id: 'run_failed',
  kind: 'trigger',
  Footer: () => (
    <NoSettings
      hints={[
        __(
          'Starts once for each run that fails for good. A step that is waiting to try again, or that is set to continue, doesn’t start it.',
          'yaymatik-automation-for-woocommerce',
        ),
        __(
          'Runs of workflows that use this trigger never start it, so a failing alert can’t start another.',
          'yaymatik-automation-for-woocommerce',
        ),
      ]}
    />
  ),
});
