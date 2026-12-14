import { messages } from '../../../model/messages';
import { fieldByKey, itemOf, listItemType } from '../../core/data';
import { defineStep } from '../../core/defineStep';
import { schemaFromFields } from '../../core/fields/catalogSchema';
import { ForEachForm } from './ForEachForm';

/** What a Get data step's list holds. Mirrors PHP `Lists::ENTITIES`. */
const queryItems: Record<string, string> = {
  orders: 'order',
  customers: 'customer',
  products: 'product',
  coupons: 'coupon',
};

/** The entity of `steps.<id>.orders` and the like, null for another path. */
export const queryListItem = (path: string) => {
  const [first, , key, ...rest] = path.split('.');
  return first === 'steps' && !rest.length && key ? (queryItems[key] ?? null) : null;
};

const catalog = window.yayMatikMeta.automation.steps.for_each!;
// Without options: any list a step above gives is accepted here; `contextIssue` checks it is above.
const sourceOnly = schemaFromFields(
  catalog.fields.map((field) => ({ ...field, options: undefined })),
  catalog.label,
);

/** Form comes from includes/Workflow/Actions/ForEachItem.php `fields()`. */
export const forEachStep = defineStep({
  id: 'for_each',
  kind: 'action',
  schema: sourceOnly,
  // PHP checks the list in `context_error()`: the trigger must give the data item it belongs to; a Get data list a step above.
  uses: ({ source }) => (source && !queryListItem(String(source)) ? [itemOf(String(source))] : []),
  contextIssue: ({ source }, fields) =>
    queryListItem(String(source)) && !fields.lists.includes(String(source))
      ? { message: messages.forEachList, field: 'source' }
      : null,
  loopItem: (config) => {
    const source = String(config.source ?? '');
    return queryListItem(source) ?? listItemType(fieldByKey(source)?.valueType ?? '');
  },
  summaryValues: {
    source: ({ source }, fields) =>
      queryListItem(String(source))
        ? (fields?.label(String(source)) ?? String(source))
        : (catalog.fields.find((field) => field.key === 'source')?.options?.find((option) => option.value === source)
            ?.label ?? String(source)),
  },
  Form: ForEachForm,
});
