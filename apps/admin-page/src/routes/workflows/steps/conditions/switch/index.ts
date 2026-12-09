import { defineStep } from '../../core/defineStep';

/** Settings come from includes/Workflow/Conditions/SwitchCases.php `fields()`. */
export const switchStep = defineStep({ id: 'switch', kind: 'condition' });
