import { Clock } from 'lucide-react';
import { __ } from '@wordpress/i18n';

import { defineStep } from '@/routes/workflows/steps/core/defineStep';
import type { Step } from '@/routes/workflows/steps/core/types';
import { Hint } from '@/routes/workflows/steps/triggers/core/CartTriggerNotes';

/** Form and checks come from includes/Pro/Workflow/Triggers/CustomerInactive.php `fields()`. */
export const customerInactiveStep = (): Step => {
  const step: Step = defineStep({
    id: 'customer_inactive',
    kind: 'trigger',
    // Whole days, like the PHP step's own `sanitize()`. Blank is null: it stays, so the form asks for a number before PHP's default would fill it.
    // A missing stop setting is off, as in PHP: only a newly picked trigger gets the default, on.
    normalize: ({ days = step.defaults().days, stop_on_order }) => ({
      days: typeof days === 'number' ? Math.round(days) : days,
      stop_on_order: stop_on_order === true,
    }),
    Footer: () => (
      <Hint icon={<Clock aria-hidden />}>{__('Checked once a day', 'yaymatik-automation-for-woocommerce')}</Hint>
    ),
  });
  return step;
};
