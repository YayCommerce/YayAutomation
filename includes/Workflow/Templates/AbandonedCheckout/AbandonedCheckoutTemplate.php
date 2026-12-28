<?php
namespace YayMatik\Workflow\Templates\AbandonedCheckout;

use YayMatik\Workflow\Core\Templates\Chain;
use YayMatik\Workflow\Core\Templates\Template;

defined( 'ABSPATH' ) || exit;

/** Abandoned checkout reminders. */
abstract class AbandonedCheckoutTemplate extends Template {

    public function workflow(): string {
        return 'abandoned_checkout';
    }

    public function category(): string {
        return 'recover_carts';
    }

    public function created(): string {
        return '2026-11-02';
    }

    protected static function reminder(): array {
        return Chain::customer_email(
            __( 'Did something go wrong at checkout?', 'yaymatik-automation-for-woocommerce' ),
            __( 'Finish your order', 'yaymatik-automation-for-woocommerce' ),
            array_merge(
                [ __( 'You were almost done. Your order isn’t placed yet, and your items are saved:', 'yaymatik-automation-for-woocommerce' ) ],
                Chain::ITEM_LINES,
                [ __( 'If something went wrong, reply to this email and we’ll help.', 'yaymatik-automation-for-woocommerce' ) ]
            )
        );
    }
}
