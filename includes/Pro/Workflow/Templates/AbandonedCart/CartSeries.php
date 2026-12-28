<?php
namespace YayMatik\Pro\Workflow\Templates\AbandonedCart;

use YayMatik\Workflow\Core\Templates\Chain;

defined( 'ABSPATH' ) || exit;

/** Three cart reminders. */
final class CartSeries extends CartSeriesTemplate {

    public const ID = 'cart-series';

    public function name(): string {
        return __( 'Cart 3-email series', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'Three reminders with the shopper’s cart: after 1 hour, 1 day and 3 days. Stops as soon as they order.', 'yaymatik-automation-for-woocommerce' );
    }

    public function steps(): array {
        $last = Chain::customer_email(
            __( 'Last reminder about your cart', 'yaymatik-automation-for-woocommerce' ),
            __( 'Your cart is still here', 'yaymatik-automation-for-woocommerce' ),
            array_merge( [ __( 'This is our last reminder. Your items are one click away:', 'yaymatik-automation-for-woocommerce' ) ], Chain::ITEM_LINES )
        );
        return self::series( [ Chain::email( 'email-3', $last ) ] );
    }
}
