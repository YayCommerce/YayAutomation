import { fieldByKey, itemOf, listItemType } from '../../core/data';
import { defineStep } from '../../core/defineStep';

/** Form comes from includes/Workflow/Actions/ForEachItem.php `fields()`. */
export const forEachStep = defineStep({
  id: 'for_each',
  kind: 'action',
  // PHP checks the list in `context_error()`: the trigger must give the data item it belongs to.
  uses: ({ source }) => (source ? [itemOf(String(source))] : []),
  loopItem: (config) => listItemType(fieldByKey(String(config.source ?? ''))?.valueType ?? ''),
});
