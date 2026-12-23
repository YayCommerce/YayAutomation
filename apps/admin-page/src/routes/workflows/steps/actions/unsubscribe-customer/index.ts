import { defineStep } from '../../core/defineStep';

/** No settings: includes/Workflow/Actions/UnsubscribeCustomer.php unsubscribes the customer's billing email. */
export const unsubscribeCustomerStep = defineStep({ id: 'unsubscribe_customer', kind: 'action' });
