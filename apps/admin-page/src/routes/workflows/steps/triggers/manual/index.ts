import { defineStep } from '../../core/defineStep';

/** From includes/Workflow/Triggers/Manual.php, which has no fields: Run now starts it. */
export const manualStep = defineStep({ id: 'manual', kind: 'trigger' });
