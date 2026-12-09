import { defineStep } from '../../core/defineStep';

/** Form and checks come from includes/Workflow/Actions/Stop.php `fields()`. */
export const stopStep = defineStep({ id: 'stop', kind: 'action' });
