<?php
namespace YayMatik\Workflow\Templates\AbandonedCart;

use YayMatik\Workflow\Core\Templates\Chain;
use YayMatik\Workflow\Core\Templates\Template;

defined( 'ABSPATH' ) || exit;

/** Abandoned cart reminders. */
abstract class AbandonedCartTemplate extends Template {

    public function workflow(): string {
        return 'abandoned_cart';
    }

    public function category(): string {
        return 'recover_carts';
    }

    public function created(): string {
        return '2026-11-02';
    }

    /** The first reminder, an hour after the cart is abandoned. */
    protected static function first(): array {
        return Chain::customer_email(
            __( 'You left something in your cart', 'yaymatik-automation-for-woocommerce' ),
            __( 'Your cart is saved', 'yaymatik-automation-for-woocommerce' ),
            array_merge( [ __( 'We saved the items you left at {{ site.name }}:', 'yaymatik-automation-for-woocommerce' ) ], Chain::ITEM_LINES )
        );
    }
}
