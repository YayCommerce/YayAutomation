import type { StepId } from '@yaymatik/types';
import { __ } from '@wordpress/i18n';

import { rulesSummary } from '../../conditions/criteria';
import { defineStep } from '../../core/defineStep';
import { GetDataForm } from './GetDataForm';
import { defaults, entityFields, normalize, schemaFor, type GetDataConfig } from './schema';

/** The entity a Get data step finds, and what the preview calls it. Mirrors PHP `Lists::ENTITIES`. */
const lists = {
  get_orders: {
    item: 'order',
    noun: __('orders', 'yaymatik-automation-for-woocommerce'),
    all: __('All orders', 'yaymatik-automation-for-woocommerce'),
  },
  get_customers: {
    item: 'customer',
    noun: __('customers', 'yaymatik-automation-for-woocommerce'),
    all: __('All customers', 'yaymatik-automation-for-woocommerce'),
  },
  get_products: {
    item: 'product',
    noun: __('products', 'yaymatik-automation-for-woocommerce'),
    all: __('All products', 'yaymatik-automation-for-woocommerce'),
  },
  get_coupons: {
    item: 'coupon',
    noun: __('coupons', 'yaymatik-automation-for-woocommerce'),
    all: __('All coupons', 'yaymatik-automation-for-woocommerce'),
  },
} as const;

/** Form comes from includes/Workflow/Actions/GetData.php `fields()`: filters like a Condition's, and an order. */
const getDataStep = (id: keyof typeof lists) => {
  const { item, noun, all } = lists[id];
  const sort = window.yayMatikMeta.automation.steps[id as StepId]!.fields.find((field) => field.key === 'sort')!;
  return defineStep<GetDataConfig>({
    id: id as StepId,
    kind: 'action',
    schema: schemaFor(item),
    defaults,
    normalize,
    // Filters read the store's own data, never the trigger's.
    uses: () => [],
    summaryValues: {
      rules: (config) => (config.rules.length ? rulesSummary(config, entityFields(item)) : all),
    },
    Form: (props) => <GetDataForm {...props} stepId={id} item={item} noun={noun} sort={sort} />,
  });
};

export const getOrdersStep = getDataStep('get_orders');
export const getCustomersStep = getDataStep('get_customers');
export const getProductsStep = getDataStep('get_products');
export const getCouponsStep = getDataStep('get_coupons');
