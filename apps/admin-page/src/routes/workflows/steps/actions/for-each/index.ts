import { fieldByKey, listItemType } from '../../core/data';
import { defineStep } from '../../core/defineStep';

/** Form comes from includes/Workflow/Actions/ForEachItem.php `fields()`. */
export const forEachStep = defineStep({
  id: 'for_each',
  kind: 'action',
  loopItem: (config) => listItemType(fieldByKey(String(config.source ?? ''))?.valueType ?? ''),
});
