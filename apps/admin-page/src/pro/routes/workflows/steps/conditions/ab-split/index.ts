import { defineStep } from '@/routes/workflows/steps/core/defineStep';
import type { Step } from '@/routes/workflows/steps/core/types';

/** Settings come from includes/Pro/Workflow/Conditions/AbSplit.php `fields()`. */
export const abSplitStep = (): Step => defineStep({ id: 'ab_split', kind: 'condition' });
