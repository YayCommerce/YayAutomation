import { defineStep } from '../../core/defineStep';

/** From includes/Workflow/Triggers/ProductLowStock.php, which has no fields: nothing to set. */
export const productLowStockStep = defineStep({ id: 'product_low_stock', kind: 'trigger' });
