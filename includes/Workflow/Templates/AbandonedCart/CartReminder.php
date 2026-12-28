<?php
namespace YayMatik\Workflow\Templates\AbandonedCart;

use YayMatik\Workflow\Core\Templates\Chain;

defined( 'ABSPATH' ) || exit;

/** One reminder an hour after a cart is abandoned. */
final class CartReminder extends AbandonedCartTemplate {

    public const ID = 'cart-reminder';

    public function name(): string {
        return __( 'Cart reminder', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'An hour after a cart is abandoned, email the shopper their cart. Stops as soon as they order.', 'yaymatik-automation-for-woocommerce' );
    }

    public function steps(): array {
        return Chain::line( 'cart_abandoned', [ Chain::wait( 'wait-1', 1, 'hours' ), Chain::email( 'email-1', self::first() ) ] );
    }
}
