import { defineStep } from '../../core/defineStep';
import { CouponField } from './CouponField';

/** Form comes from includes/Workflow/Actions/FindCoupon.php `fields()`; the coupon is searched. */
export const findCouponStep = defineStep({
  id: 'find_coupon',
  kind: 'action',
  own: { coupon: CouponField },
});
