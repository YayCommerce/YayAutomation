<?php
namespace YayMatik\Workflow\Templates\AbandonedCheckout;

use YayMatik\Workflow\Core\Templates\Chain;

defined( 'ABSPATH' ) || exit;

/** The checkout reminder, then a coupon a day later. */
final class CheckoutReminderCoupon extends AbandonedCheckoutTemplate {

    public const ID = 'checkout-reminder-coupon';

    public function name(): string {
        return __( 'Checkout reminder + coupon', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'A reminder after 1 hour, then a 10% off coupon valid for 7 days after 1 day. Stops as soon as they order.', 'yaymatik-automation-for-woocommerce' );
    }

    public function steps(): array {
        $coupon = Chain::customer_email(
            __( '{{ steps.coupon.amount }} off to finish your order', 'yaymatik-automation-for-woocommerce' ),
            __( 'Your order is still waiting', 'yaymatik-automation-for-woocommerce' ),
            array_merge(
                [ __( 'Use this coupon for {{ steps.coupon.amount }} off your order:', 'yaymatik-automation-for-woocommerce' ), Chain::COUPON_LINE ],
                Chain::ITEM_LINES
            )
        );
        return Chain::line(
            'checkout_abandoned',
            [
                Chain::wait( 'wait-1', 1, 'hours' ),
                Chain::email( 'email-1', self::reminder() ),
                Chain::wait( 'wait-2', 23, 'hours' ),
                Chain::coupon(
                    [
                        'amount'      => 10,
                        'expiry_days' => 7,
                    ]
                ),
                Chain::email( 'email-2', $coupon ),
            ]
        );
    }
}
