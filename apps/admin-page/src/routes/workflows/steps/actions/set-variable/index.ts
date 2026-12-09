import { defineStep } from '../../core/defineStep';

/** Form and checks come from includes/Workflow/Actions/SetVariable.php `fields()`. */
export const setVariableStep = defineStep({ id: 'set_variable', kind: 'action' });
