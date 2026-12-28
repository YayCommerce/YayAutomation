<?php
namespace YayMatik\Workflow\Templates\AbandonedCheckout;

use YayMatik\Workflow\Core\Templates\Chain;

defined( 'ABSPATH' ) || exit;

/** One reminder an hour after a checkout is abandoned. */
final class CheckoutReminder extends AbandonedCheckoutTemplate {

    public const ID = 'checkout-reminder';

    public function name(): string {
        return __( 'Checkout reminder', 'yaymatik-automation-for-woocommerce' );
    }

    public function description(): string {
        return __( 'An hour after a checkout is abandoned, email the shopper the order they started. Stops as soon as they order.', 'yaymatik-automation-for-woocommerce' );
    }

    public function steps(): array {
        return Chain::line( 'checkout_abandoned', [ Chain::wait( 'wait-1', 1, 'hours' ), Chain::email( 'email-1', self::reminder() ) ] );
    }
}
