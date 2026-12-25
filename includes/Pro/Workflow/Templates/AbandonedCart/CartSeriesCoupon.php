<?php
namespace YayMatik\Pro\Workflow\Templates\AbandonedCart;

use YayMatik\Workflow\Core\Templates\Chain;

defined( 'ABSPATH' ) || exit;

/** Three cart reminders, the last with a coupon. */
final class CartSeriesCoupon extends CartSeriesTemplate {

    public const ID = 'cart-series-coupon';

    public function name(): string {
        return __( 'Cart 3-email series + coupon', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Three reminders with the shopper’s cart; the last adds a 10% off coupon valid for 7 days. Stops as soon as they order.', 'yaymatik-automation-for-woocommerce' );
    }

    public function steps(): array {
        $last = Chain::customer_email(
            __( '{{ steps.coupon.amount }} off the cart you left', 'yaymatik-automation-for-woocommerce' ),
            __( 'A little something to help you decide', 'yaymatik-automation-for-woocommerce' ),
            array_merge(
                [ __( 'Use this coupon for {{ steps.coupon.amount }} off your order:', 'yaymatik-automation-for-woocommerce' ), Chain::COUPON_LINE ],
                Chain::ITEM_LINES
            )
        );
        return self::series(
            [
                Chain::coupon(
                    [
                        'amount'      => 10,
                        'expiry_days' => 7,
                    ]
                ),
                Chain::email( 'email-3', $last ),
            ]
        );
    }
}
