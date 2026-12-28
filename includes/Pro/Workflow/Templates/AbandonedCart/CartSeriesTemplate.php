<?php
namespace YayMatik\Pro\Workflow\Templates\AbandonedCart;

use YayMatik\Workflow\Core\Templates\Chain;
use YayMatik\Workflow\Templates\AbandonedCart\AbandonedCartTemplate;

defined( 'ABSPATH' ) || exit;

/** Three cart reminders: after 1 hour, 1 day and 3 days. */
abstract class CartSeriesTemplate extends AbandonedCartTemplate {

    /**
     * The three reminders; the last one's email is the version's own, and may come after a coupon step.
     *
     * @param array[] $last
     */
    protected static function series( array $last ): array {
        $second = Chain::customer_email(
            __( 'Still thinking it over?', 'yaymatik-automation-for-woocommerce' ),
            __( 'Your cart is waiting', 'yaymatik-automation-for-woocommerce' ),
            array_merge( [ __( 'Your cart is still saved. Pick up where you left off:', 'yaymatik-automation-for-woocommerce' ) ], Chain::ITEM_LINES )
        );
        return Chain::line(
            'cart_abandoned',
            array_merge(
                [
                    Chain::wait( 'wait-1', 1, 'hours' ),
                    Chain::email( 'email-1', self::first() ),
                    Chain::wait( 'wait-2', 23, 'hours' ),
                    Chain::email( 'email-2', $second ),
                    Chain::wait( 'wait-3', 2, 'days' ),
                ],
                $last
            )
        );
    }
}
